<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class CanaryWorker
{
    private TrainCanary $canary;
    private Accounts $accounts;
    private TrainAdapter $adapter;

    public function __construct(private Store $store, private Projects $projects, private Audit $audit)
    {
        $this->canary = new TrainCanary($store, $projects, $audit);
        $this->accounts = new Accounts($store, $audit);
        $this->adapter = new TrainAdapter();
    }

    public function authorizedStep(Actor $actor, int $project, int $train): array
    {
        $view = $this->canary->detail($actor, $project, $train);
        if (!$actor->has('release_manager')) {
            $id = $view['plan']['policy']['environment_id'] ?? null;
            $environment = $id === null ? null : (new TrainEnvironments($this->store, $this->projects, $this->audit))->authorized($actor, $project, $id);
            if (($environment['owner_id'] ?? null) !== $actor->accountId) throw new Problem(403, 'canary_operator_required');
        }
        if ($view['plan'] === null) throw new Problem(409, 'canary_policy_not_approved');
        $this->step($view['plan']['id']);
        return $this->canary->detail($actor, $project, $train);
    }

    public function step(int $id): array
    {
        $plan = $this->canary->policy($id);
        $action = $this->claim($plan);
        if ($action === null) {
            return (new CanaryMetrics($this->store, $this->canary))->collect($id);
        }
        $state = 'unknown';
        try {
            [$state, $receipt] = $this->perform($plan, $action);
        } catch (Problem $error) {
            $receipt = ['error' => $error->reason];
            if ($error->status === 409) $state = 'conflict';
        }
        return $this->store->transaction(function () use ($plan, $action, $state, $receipt): array {
            $this->lockProject($plan);
            $live = $this->canary->policy($plan['id'], true);
            $changed = $this->store->execute('UPDATE train_canary_actions SET state=?,receipt=?,lease_token=NULL,lease_until=NULL,
                verified_at=IF(?=\'verified\',UTC_TIMESTAMP(6),NULL) WHERE id=? AND lease_token=?',
                [$state, json_encode($receipt, JSON_THROW_ON_ERROR), $state, $action['id'], $action['lease_token']]);
            if (!$changed) return $live;
            $id = $plan['id'];
            if ($state === 'conflict') {
                $reason = $action['kind'] === 'restore' ? $live['reason'] : 'deployment_readback_conflict';
                $this->store->execute("UPDATE train_canary_policies SET state='blocked',gate='blocked',reason=? WHERE id=?", [$reason, $id]);
                $this->store->execute("UPDATE release_trains SET state='paused' WHERE id=?", [$plan['train_id']]);
            } elseif ($state !== 'verified') {
                if ($action['kind'] === 'deploy') {
                    $this->store->execute("UPDATE train_canary_policies SET gate='waiting',reason=? WHERE id=?",
                        [$state === 'waiting' ? 'release_clearance_required' : 'deployment_result_pending', $id]);
                }
            } elseif (!$this->store->one("SELECT id FROM train_canary_actions WHERE policy_id=? AND wave=? AND kind=? AND state<>'verified' LIMIT 1",
                [$id, $action['wave'], $action['kind']])) {
                if ($action['kind'] === 'restore') {
                    $this->store->execute("UPDATE train_canary_policies SET state='recovered' WHERE id=?", [$id]);
                    $this->store->execute("UPDATE release_trains SET state='recovered' WHERE id=?", [$plan['train_id']]);
                    $this->store->execute('UPDATE train_windows SET released_at=UTC_TIMESTAMP(6) WHERE train_id=? AND released_at IS NULL', [$plan['train_id']]);
                } else {
                    $this->store->execute("UPDATE train_canary_policies SET opened_at=UTC_TIMESTAMP(6),reason='waiting_for_windows' WHERE id=?", [$id]);
                }
            }
            return $this->canary->policy($id);
        });
    }

    private function claim(array $plan): ?array
    {
        return $this->store->transaction(function () use ($plan): ?array {
            $this->lockProject($plan);
            $live = $this->canary->policy($plan['id'], true);
            if (!in_array($live['state'], ['running', 'recovering'], true)) return null;
            $kind = $live['state'] === 'running' ? 'deploy' : 'restore';
            $action = $this->store->one("SELECT *,lease_until>UTC_TIMESTAMP(6) AS leased FROM train_canary_actions
                WHERE policy_id=? AND wave=? AND kind=? AND state<>'verified' ORDER BY id LIMIT 1 FOR UPDATE",
                [$plan['id'], $live['current_wave'], $kind]);
            if (!$action || $action['leased'] || $action['state'] === 'conflict') return null;
            $action['lease_token'] = bin2hex(random_bytes(16));
            $this->store->execute("UPDATE train_canary_actions SET state='working',lease_token=?,lease_until=TIMESTAMPADD(SECOND,90,UTC_TIMESTAMP(6)) WHERE id=?",
                [$action['lease_token'], $action['id']]);
            $action['expected'] = TrainCanary::decode($action['expected']);
            return $action;
        });
    }

    private function perform(array $plan, array $action): array
    {
        $expected = $action['expected'];
        $key = $action['operation_key'];
        $target = $expected['target'] + ['operation' => $key];
        $existing = $this->adapter->call('canary-result', $target);
        foreach (['scope', 'service', 'deployment_key', 'operation'] as $field) {
            if (($existing[$field] ?? null) !== $target[$field]) throw new Problem(503, 'canary_result_identity_invalid');
        }
        if (!is_bool($existing['found'] ?? null)) throw new Problem(503, 'canary_result_identity_invalid');
        $actual = CanaryRuntime::current($expected['target']);
        if ($existing['found']) {
            $response = $existing['receipt'] ?? null;
        } else {
            if (!$this->stillAuthorized($plan, $action)) return ['waiting', ['error' => 'canary_clearance_required']];
            if (CanaryRuntime::identity($actual) != $expected['from']) {
                return ['conflict', ['error' => 'canary_runtime_changed', 'observed' => $actual]];
            }
            $payload = $target + ['expected' => $expected['from'], 'desired' => $expected['to']];
            if ($action['kind'] === 'deploy') {
                $file = $this->store->one('SELECT content FROM artifact_contents WHERE tenant_id=? AND project_id=? AND artifact_id=?',
                    [$plan['tenant_id'], $plan['project_id'], $expected['artifact_id']]);
                if (!$file || hash('sha256', $file['content']) !== $expected['to']['candidate_digest']) throw new Problem(409, 'artifact_integrity_error');
                $payload['content_base64'] = base64_encode($file['content']);
            }
            $response = $this->adapter->call($action['kind'] === 'deploy' ? 'canary-apply' : 'canary-restore', $payload);
            $actual = CanaryRuntime::current($expected['target']);
        }
        if (!is_array($response)) throw new Problem(503, 'canary_receipt_invalid');
        $receipt = CanaryRuntime::snapshot($response, $expected['target']);
        if (!CanaryRuntime::verify($receipt, $expected['to'], $key)) throw new Problem(503, 'canary_receipt_invalid');
        if (!CanaryRuntime::verify($actual, $expected['to'], $key) || CanaryRuntime::identity($actual) != CanaryRuntime::identity($receipt)) {
            return ['unknown', ['error' => 'canary_readback_pending', 'provider_receipt' => $receipt, 'observed' => $actual]];
        }
        return ['verified', ['provider_receipt' => $receipt, 'observed' => $actual]];
    }

    private function stillAuthorized(array $plan, array $action): bool
    {
        $live = $this->canary->policy($plan['id']);
        $state = $action['kind'] === 'deploy' ? 'running' : 'recovering';
        if ($live['state'] !== $state || $live['current_wave'] !== $action['wave']) return false;
        $actor = $this->accounts->find($plan['tenant_id'], $action['requested_by']);
        $train = (new ReleaseTrains($this->store, $this->projects, $this->audit))->current($actor, $plan['project_id'], $plan['train_id']);
        if ($action['kind'] === 'deploy') {
            $expected=is_string($action['expected'])?json_decode($action['expected'],true,flags:JSON_THROW_ON_ERROR):$action['expected'];
            return IncidentFreeze::blocking($this->store,$plan['tenant_id'],$plan['project_id'],$train['production_id'],$action['service_id'],
                $expected['artifact_id'],$expected['to']['candidate_digest'])===null && $this->canary->deploymentAuthorized($actor,$plan,$train);
        }
        $env = (new TrainEnvironments($this->store, $this->projects, $this->audit))->authorized($actor, $plan['project_id'], $train['production_id']);
        return $train['train_rev'] === $plan['revision'] && $train['state'] === 'paused'
            && $env['environment_rev'] === $plan['production_rev'] && $env['owner_id'] === $actor->accountId;
    }

    private function lockProject(array $plan): void
    {
        $this->store->one('SELECT id FROM projects WHERE tenant_id=? AND id=? FOR UPDATE', [$plan['tenant_id'], $plan['project_id']]);
    }
}

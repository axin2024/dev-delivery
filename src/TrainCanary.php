<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class TrainCanary
{
    private ReleaseTrains $trains;
    private TrainEnvironments $environments;
    private ReleaseConnections $connections;

    public function __construct(private Store $store, private Projects $projects, private Audit $audit)
    {
        $this->trains = new ReleaseTrains($store, $projects, $audit);
        $this->environments = new TrainEnvironments($store, $projects, $audit);
        $this->connections = new ReleaseConnections($store, $projects, $audit);
    }

    public function detail(Actor $actor, int $project, int $train): array
    {
        $current = $this->trains->current($actor, $project, $train);
        $versions = $this->store->all('SELECT id,policy_revision,policy_digest,state,reason,approved_at FROM train_canary_policies
            WHERE tenant_id=? AND project_id=? AND train_id=? AND revision=? ORDER BY policy_revision DESC',
            [$actor->tenantId, $project, $train, $current['train_rev']]);
        $plan = $this->active($train, $current['train_rev']);
        $draft = $versions && $versions[0]['state'] === 'draft' ? $this->policy($versions[0]['id']) : null;
        if ($plan === null) return ['plan' => null, 'draft' => $draft, 'versions' => $versions, 'actions' => [], 'windows' => []];
        $actions = $this->store->all('SELECT service_id,wave,kind,operation_key,state,receipt,verified_at FROM train_canary_actions
            WHERE policy_id=? ORDER BY id', [$plan['id']]);
        $windows = $this->store->all('SELECT service_id,wave,window_start,window_end,samples,receipt_digest FROM train_canary_metrics
            WHERE policy_id=? ORDER BY wave DESC,window_start DESC,service_id LIMIT 150', [$plan['id']]);
        foreach ($actions as &$action) {
            $action['receipt'] = $action['receipt'] === null ? null : self::decode($action['receipt']);
        }
        foreach ($windows as &$window) {
            $window['samples'] = self::decode($window['samples']);
        }
        return ['plan' => $plan, 'draft' => $draft, 'versions' => $versions, 'actions' => $actions, 'windows' => $windows];
    }

    public function preview(Actor $actor, int $project, int $train, array $input): array
    {
        if (!$actor->has('release_manager')) throw new Problem(403, 'project_release_manager_required');
        $current = $this->trains->current($actor, $project, $train);
        $revision = Input::integer($input, 'revision', 1);
        $previous = Input::integer($input, 'previous_policy_revision', 0);
        if ($current['train_rev'] !== $revision || !in_array($current['state'], ['frozen', 'scheduled'], true)) {
            throw new Problem(409, 'train_revision_changed');
        }
        $manifest = $this->trains->version($actor, $project, $train, $revision);
        $environment = $this->environments->authorized($actor, $project, $current['production_id']);
        $terms = self::terms($input);
        $components = [];
        foreach (self::decode($manifest['manifest'])['components'] as $pin) {
            $service = $pin['service_id'];
            $connection = $this->connections->connection($service) ?? throw new Problem(409, 'canary_connection_required', ['service_id' => $service]);
            $ci = $this->connections->proof($actor->tenantId, $project, $pin['artifact_id'], $connection);
            $target = ['scope' => implode(':', [$actor->tenantId, $project, $current['production_id']]), 'service' => $service,
                'deployment_key' => $connection['deployment_key']];
            $baseline = CanaryRuntime::current($target);
            if (!in_array($baseline['traffic_bps'], [0, 10000], true)) {
                throw new Problem(409, 'canary_environment_already_split', ['service_id' => $service]);
            }
            $healthy = $baseline['traffic_bps'] === 0 ? $baseline['baseline_digest'] : $baseline['candidate_digest'];
            if ($healthy === $pin['digest'] || $ci['digest'] !== $pin['digest']) {
                throw new Problem(409, 'canary_candidate_matches_baseline', ['service_id' => $service]);
            }
            $components[] = ['service_id' => $service, 'connection' => $connection, 'target' => $target,
                'build' => $ci, 'baseline' => $baseline, 'healthy_digest' => $healthy];
        }
        $policy = $terms + ['environment_id' => $current['production_id'], 'components' => $components];
        $digest = hash('sha256', json_encode([$manifest['manifest_sha'], $environment['environment_rev'], $policy], JSON_THROW_ON_ERROR));
        return $this->store->transaction(function () use ($actor, $project, $train, $revision, $previous, $manifest, $environment, $policy, $digest): array {
            $this->projects->lockForRelease($actor, $project);
            $live = $this->trains->current($actor, $project, $train);
            if ($live['train_rev'] !== $revision || !in_array($live['state'], ['frozen', 'scheduled'], true)) {
                throw new Problem(409, 'train_revision_changed');
            }
            self::ensureCanaryMode($this->store, $train, $revision);
            $latest = $this->store->one('SELECT id,policy_revision,policy_digest,state FROM train_canary_policies
                WHERE train_id=? AND revision=? ORDER BY policy_revision DESC LIMIT 1', [$train, $revision]);
            if ($latest && $latest['policy_revision'] === $previous + 1 && $latest['policy_digest'] === $digest) {
                return $this->policy($latest['id']);
            }
            if (($latest['policy_revision'] ?? 0) !== $previous) throw new Problem(409, 'canary_policy_changed');
            $this->assertConfiguration($actor, $project, $policy, $environment['environment_rev']);
            $id = $this->store->insert('INSERT INTO train_canary_policies
                (tenant_id,project_id,train_id,revision,policy_revision,production_rev,manifest_digest,policy,policy_digest) VALUES (?,?,?,?,?,?,?,?,?)',
                [$actor->tenantId, $project, $train, $revision, $previous + 1, $environment['environment_rev'], $manifest['manifest_sha'],
                    json_encode($policy, JSON_THROW_ON_ERROR), $digest]);
            $this->audit->record($actor, 'project', $project, 'canary_policy_previewed', ['policy_id' => $id, 'train_id' => $train, 'digest' => $digest]);
            return $this->policy($id);
        });
    }

    public function approve(Actor $actor, int $project, int $train, array $input): array
    {
        return $this->store->transaction(function () use ($actor, $project, $train, $input): array {
            $this->projects->lockForApproval($actor, $project);
            [$live, $row] = $this->selected($actor, $project, $train, $input);
            $this->requireOwner($actor, $project, $live['production_id']);
            (new TrainPilot($this->store))->requireEnabled($actor);
            self::ensureCanaryMode($this->store, $train, $live['train_rev']);
            if ($row['state'] === 'approved') return $row;
            $latest = $this->store->one('SELECT id FROM train_canary_policies WHERE train_id=? AND revision=? ORDER BY policy_revision DESC LIMIT 1',
                [$train, $live['train_rev']]);
            if ($row['state'] !== 'draft' || $latest['id'] !== $row['id'] || !in_array($live['state'], ['frozen', 'scheduled'], true)) {
                throw new Problem(409, 'canary_policy_changed');
            }
            $this->assertConfiguration($actor, $project, $row['policy'], $row['production_rev']);
            foreach ($row['policy']['components'] as $component) {
                $observed = CanaryRuntime::current($component['target']);
                if (CanaryRuntime::identity($observed) != CanaryRuntime::identity($component['baseline'])) {
                    throw new Problem(409, 'canary_baseline_changed');
                }
            }
            $this->store->execute("UPDATE train_canary_policies SET state='superseded' WHERE train_id=? AND revision=? AND state='approved'",
                [$train, $live['train_rev']]);
            $this->store->execute("UPDATE train_canary_policies SET state='approved',approved_by=?,approved_at=UTC_TIMESTAMP(6) WHERE id=?",
                [$actor->accountId, $row['id']]);
            $this->audit->record($actor, 'project', $project, 'canary_policy_approved', ['policy_id' => $row['id'], 'train_id' => $train, 'digest' => $row['policy_digest']]);
            return $this->policy($row['id']);
        });
    }

    public function advance(Actor $actor, int $project, int $train, array $input): array
    {
        $wave = Input::integer($input, 'wave', 1, 32);
        if (!$actor->has('release_manager')) throw new Problem(403, 'project_release_manager_required');
        if ($wave > 1) {
            $live = $this->trains->current($actor, $project, $train);
            $active = $this->active($train, $live['train_rev']);
            if ($active !== null && $active['current_wave'] === $wave - 1 && $active['gate'] === 'allowed') {
                (new CanaryMetrics($this->store, $this))->collect($active['id']);
            }
        }
        return $this->store->transaction(function () use ($actor, $project, $train, $input, $wave): array {
            $this->projects->lockForRelease($actor, $project);
            [$live, $row] = $this->selected($actor, $project, $train, $input);
            if ($wave === $row['current_wave'] && in_array($row['state'], ['running', 'completed'], true)) return $row;
            if ($wave !== $row['current_wave'] + 1 || !isset($row['policy']['traffic_waves'][$wave - 1])
                || !in_array($row['state'], ['approved', 'running'], true)) throw new Problem(409, 'canary_wave_not_available');
            self::environmentFence($this->store, $actor->tenantId, $project, $live['production_id'], $train);
            if ($this->store->one('SELECT 1 FROM deployments WHERE tenant_id=? AND project_id=? AND environment_id=? AND active_slot=1',
                [$actor->tenantId, $project, $live['production_id']])) throw new Problem(409, 'environment_deployment_in_progress');
            if (!$this->deploymentAuthorized($actor, $row, $live)) throw new Problem(409, 'canary_release_clearance_required');
            if ($wave > 1 && ($row['gate'] !== 'allowed' || !CanaryMetrics::fresh($this->store, $row))) {
                throw new Problem(409, 'canary_gate_closed', ['reason' => $row['reason'] ?? 'waiting_for_fresh_windows']);
            }
            foreach ($row['policy']['components'] as $component) {
                $from = $wave === 1 ? $component['baseline'] : $this->observed($row['id'], $component['service_id'], $wave - 1);
                IncidentFreeze::guard($this->store,$actor->tenantId,$project,$live['production_id'],$component['service_id'],$component['build']['artifact_id'],$component['build']['digest']);
                $this->queue($row, $component, $actor->accountId, $wave, 'deploy', $from,
                    ['candidate_digest' => $component['build']['digest'], 'baseline_digest' => $component['healthy_digest'],
                        'traffic_bps' => $row['policy']['traffic_waves'][$wave - 1]]);
            }
            $this->store->execute("UPDATE train_canary_policies SET state='running',current_wave=?,gate='waiting',reason='deployment_pending',opened_at=NULL WHERE id=?",
                [$wave, $row['id']]);
            $this->store->execute("UPDATE release_trains SET state='running' WHERE id=?", [$train]);
            $this->audit->record($actor, 'project', $project, 'canary_wave_accepted', ['policy_id' => $row['id'], 'wave' => $wave]);
            return $this->policy($row['id']);
        });
    }

    public function recover(Actor $actor, int $project, int $train, array $input): array
    {
        return $this->store->transaction(function () use ($actor, $project, $train, $input): array {
            $this->projects->lockForApproval($actor, $project);
            [$live, $row] = $this->selected($actor, $project, $train, $input);
            $this->requireOwner($actor, $project, $live['production_id']);
            if (in_array($row['state'], ['recovering', 'recovered'], true)) return $row;
            if ($row['state'] !== 'blocked' || $row['reason'] !== 'error_threshold_exceeded') {
                throw new Problem(409, 'canary_restore_unconfirmed');
            }
            if ($this->store->one("SELECT 1 FROM train_canary_actions WHERE policy_id=? AND kind='restore' LIMIT 1", [$row['id']])) {
                throw new Problem(409, 'canary_restore_reconciliation_required');
            }
            $this->queueRestoration($row, $actor->accountId);
            return $this->policy($row['id']);
        });
    }

    public function queueRestoration(array $row, int $actor): void
    {
        foreach (array_reverse($row['policy']['components']) as $component) {
            $from = $this->observed($row['id'], $component['service_id'], $row['current_wave']);
            $this->queue($row, $component, $actor, $row['current_wave'], 'restore', $from,
                ['candidate_digest' => null, 'baseline_digest' => $component['healthy_digest'], 'traffic_bps' => 0]);
        }
        $this->store->execute("UPDATE train_canary_policies SET state='recovering' WHERE id=?", [$row['id']]);
    }

    private function queue(array $row, array $component, int $actor, int $wave, string $kind, array $from, array $to): void
    {
        $key = bin2hex(random_bytes(16));
        $expected = ['target' => $component['target'], 'from' => CanaryRuntime::identity($from), 'to' => $to,
            'artifact_id' => $component['build']['artifact_id']];
        $this->store->execute('INSERT INTO train_canary_actions (policy_id,service_id,wave,kind,operation_key,requested_by,expected) VALUES (?,?,?,?,?,?,?)',
            [$row['id'], $component['service_id'], $wave, $kind, $key, $actor, json_encode($expected, JSON_THROW_ON_ERROR)]);
    }

    public function observed(int $policy, int $service, int $wave): array
    {
        $row = $this->store->one("SELECT receipt FROM train_canary_actions WHERE policy_id=? AND service_id=? AND wave=? AND kind='deploy' AND state='verified'",
            [$policy, $service, $wave]) ?? throw new Problem(409, 'canary_deployment_unverified');
        return self::decode($row['receipt'])['observed'];
    }

    public function deploymentAuthorized(Actor $actor, array $row, array $live): bool
    {
        if (!$actor->has('release_manager') || $live['train_rev'] !== $row['revision'] || !in_array($live['state'], ['scheduled','running'], true)) return false;
        $window = $this->store->one('SELECT g.production_rev,g.manifest_sha FROM train_windows w JOIN train_release_clearances g ON g.window_id=w.id
            WHERE w.train_id=? AND w.revision=? AND w.released_at IS NULL AND w.starts_at<=UTC_TIMESTAMP(6) AND w.ends_at>UTC_TIMESTAMP(6)',
            [$row['train_id'], $row['revision']]);
        if (!$window || $window['production_rev'] !== $row['production_rev'] || $window['manifest_sha'] !== $row['manifest_digest']) return false;
        $gates = (new TrainReadiness($this->store, $this->projects, $this->audit))->gates($actor, $row['project_id'], $row['train_id']);
        return $gates['ready'] && $gates['production']['environment_rev'] === $row['production_rev'];
    }

    private function requireOwner(Actor $actor, int $project, int $environment): void
    {
        if ($this->environments->authorized($actor, $project, $environment)['owner_id'] !== $actor->accountId) {
            throw new Problem(403, 'environment_owner_required');
        }
    }

    private function assertConfiguration(Actor $actor, int $project, array $policy, int $environmentRevision): void
    {
        if ($this->environments->authorized($actor, $project, $policy['environment_id'])['environment_rev'] !== $environmentRevision) {
            throw new Problem(409, 'environment_revision_changed');
        }
        if (!TrainAdapter::configured() || !TrainAdapter::configured('metrics')) throw new Problem(503, 'canary_connections_unconfigured');
        foreach ($policy['components'] as $component) {
            if ($this->connections->connection($component['service_id']) != $component['connection']) {
                throw new Problem(409, 'connection_revision_changed');
            }
        }
    }

    private function selected(Actor $actor, int $project, int $train, array $input): array
    {
        $live = $this->trains->current($actor, $project, $train);
        $revision = Input::integer($input, 'policy_revision', 1);
        $digest = Input::sha256($input, 'policy_digest');
        $row = $this->store->one('SELECT id,policy_digest FROM train_canary_policies WHERE train_id=? AND revision=? AND policy_revision=?',
            [$train, $live['train_rev'], $revision]);
        if (!$row || $row['policy_digest'] !== $digest) throw new Problem(409, 'canary_policy_changed');
        return [$live, $this->policy($row['id'], true)];
    }

    public function policy(int $id, bool $lock = false): array
    {
        $row = $this->store->one('SELECT *,UNIX_TIMESTAMP(opened_at) AS opened_epoch FROM train_canary_policies WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw new Problem(404, 'canary_policy_not_found');
        $row['policy'] = self::decode($row['policy']);
        return $row;
    }

    private function active(int $train, int $revision): ?array
    {
        $row = $this->store->one("SELECT id FROM train_canary_policies WHERE train_id=? AND revision=? AND state NOT IN ('draft','superseded')
            ORDER BY policy_revision DESC LIMIT 1", [$train, $revision]);
        return $row ? $this->policy($row['id']) : null;
    }

    public static function ensureLegacyMode(Store $store, int $train, int $revision): void
    {
        if ($store->one("SELECT 1 FROM train_canary_policies WHERE train_id=? AND revision=? AND state NOT IN ('draft','superseded') LIMIT 1", [$train, $revision])) {
            throw new Problem(409, 'canary_train_uses_verified_gate');
        }
    }

    public static function environmentFence(Store $store, int $tenant, int $project, int $environment, int $exceptTrain = 0): void
    {
        $other = $store->one("SELECT c.train_id FROM train_canary_policies c JOIN release_trains t ON t.id=c.train_id
            WHERE c.tenant_id=? AND c.project_id=? AND t.production_id=? AND c.train_id<>?
            AND c.state IN ('running','recovering','blocked') LIMIT 1", [$tenant, $project, $environment, $exceptTrain]);
        if ($other) throw new Problem(409, 'environment_canary_in_progress', ['train_id' => $other['train_id']]);
    }

    private static function ensureCanaryMode(Store $store, int $train, int $revision): void
    {
        if ($store->one('SELECT 1 FROM train_wave_plans WHERE train_id=? AND revision=? LIMIT 1', [$train, $revision])) {
            throw new Problem(409, 'legacy_train_wave_plan_exists');
        }
    }

    private static function terms(array $input): array
    {
        $waves = [];
        $prior = 0;
        foreach (Input::list($input, 'traffic_waves', 2, 32) as $bps) {
            $waves[] = $prior = Input::integer(['traffic' => $bps], 'traffic', $prior + 1, 10000);
        }
        if ($prior !== 10000) throw new Problem(422, 'canary_waves_must_finish_at_full_traffic');
        $interval = Input::integer($input, 'window_seconds', 1, 3600);
        return ['traffic_waves' => $waves, 'window_seconds' => $interval,
            'max_delay_seconds' => Input::integer($input, 'max_delay_seconds', $interval, 86400),
            'min_requests' => Input::integer($input, 'min_requests', 1, 1000000000),
            'max_error_bps' => Input::integer($input, 'max_error_bps', 0, 10000),
            'consecutive_windows' => Input::integer($input, 'consecutive_windows', 1, 12),
            'automatic_restore' => Input::boolean($input, 'automatic_restore')];
    }

    public static function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}

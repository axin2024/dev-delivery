<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class CanaryMetrics
{
    public function __construct(private Store $store, private TrainCanary $canary) {}

    public function collect(int $id): array
    {
        $plan = $this->canary->policy($id);
        if ($plan['state'] !== 'running' || $plan['opened_at'] === null) return $plan;
        $wave = $plan['current_wave'];
        $observations = [];
        foreach ($plan['policy']['components'] as $component) {
            $service = $component['service_id'];
            $observed = $this->canary->observed($id, $service, $wave);
            $source = $component['target'] + ['metric_key' => $component['connection']['metric_key'],
                'deployment_id' => $observed['deployment_id'], 'candidate_digest' => $observed['candidate_digest'],
                'baseline_digest' => $observed['baseline_digest'], 'traffic_bps' => $observed['traffic_bps'], 'wave' => $wave];
            try {
                $actual = CanaryRuntime::current($component['target']);
                if (CanaryRuntime::identity($actual) != CanaryRuntime::identity($observed)) {
                    $observations[$service] = ['error' => 'deployment_readback_changed'];
                    continue;
                }
                $reported = (new TrainAdapter())->call('canary-windows', $source + [
                    'after' => (int) ceil((float) $plan['opened_epoch']), 'window_seconds' => $plan['policy']['window_seconds'],
                ], 'metrics');
                $windows = $reported['windows'] ?? null;
                $observations[$service] = is_array($windows) && array_is_list($windows) && count($windows) <= 256
                    ? ['rows' => $windows, 'source' => $source, 'actual' => $actual] : ['error' => 'metric_source_invalid'];
            } catch (Problem) {
                $observations[$service] = ['error' => 'metric_source_unavailable'];
            }
        }
        return $this->store->transaction(function () use ($id, $wave, $plan, $observations): array {
            $this->store->one('SELECT id FROM projects WHERE tenant_id=? AND id=? FOR UPDATE', [$plan['tenant_id'], $plan['project_id']]);
            $current = $this->canary->policy($id, true);
            if ($current['state'] !== 'running' || $current['current_wave'] !== $wave) return $current;
            $now = (int) $this->store->one('SELECT UNIX_TIMESTAMP() AS epoch')['epoch'];
            $states = [];
            foreach ($observations as $service => $observation) {
                $reason = $observation['error'] ?? null;
                if ($reason === null) {
                    foreach ($observation['rows'] as $row) {
                        $reason = $this->record($current, $service, $observation, $row, $now) ?? $reason;
                    }
                    $states[$service] = $this->windowState($current, $service, $now, $reason);
                } else {
                    $states[$service] = ['waiting', $reason];
                }
            }
            $gate = 'allowed';
            $reason = 'healthy_windows';
            foreach ($states as [$status, $why]) {
                if ($status === 'blocked') {
                    $gate = $status;
                    $reason = $why;
                    break;
                }
                if ($status === 'waiting') {
                    $gate = $status;
                    $reason = $why;
                }
            }
            if ($gate === 'blocked') {
                $this->store->execute("UPDATE train_canary_policies SET state='blocked',gate='blocked',reason=? WHERE id=?", [$reason, $id]);
                $this->store->execute("UPDATE release_trains SET state='paused' WHERE id=?", [$current['train_id']]);
                if ($current['policy']['automatic_restore']) $this->canary->queueRestoration($current, $current['approved_by']);
            } elseif ($gate === 'allowed' && $wave === count($current['policy']['traffic_waves'])) {
                $this->store->execute("UPDATE train_canary_policies SET state='completed',gate='allowed',reason=? WHERE id=?", [$reason, $id]);
                $this->store->execute("UPDATE release_trains SET state='completed' WHERE id=?", [$current['train_id']]);
                $this->store->execute('UPDATE train_windows SET released_at=UTC_TIMESTAMP(6) WHERE train_id=? AND released_at IS NULL', [$current['train_id']]);
            } else {
                $this->store->execute('UPDATE train_canary_policies SET gate=?,reason=? WHERE id=?', [$gate, $reason, $id]);
            }
            return $this->canary->policy($id);
        });
    }

    private function record(array $plan, int $service, array $observation, mixed $window, int $now): ?string
    {
        if (!is_array($window)) return 'metric_source_invalid';
        foreach ($observation['source'] as $key => $value) {
            if (($window[$key] ?? null) !== $value) return 'metric_identity_mismatch';
        }
        $start = $window['start'] ?? null;
        $end = $window['end'] ?? null;
        $terms = $plan['policy'];
        if (!is_int($start) || !is_int($end) || $end - $start !== $terms['window_seconds'] || $end > $now
            || $start < (int) ceil((float) $plan['opened_epoch'])) return 'metric_window_invalid';
        if ($end < $now - $terms['max_delay_seconds']) return 'metrics_arrived_late';
        $samples = [];
        foreach (['candidate', 'baseline'] as $group) {
            $votes = $window[$group] ?? null;
            $requests = is_array($votes) ? ($votes['requests'] ?? null) : null;
            $errors = is_array($votes) ? ($votes['errors'] ?? null) : null;
            if (!is_int($requests) || !is_int($errors) || $requests < 0 || $requests > 1000000000 || $errors < 0 || $errors > $requests) {
                return 'metric_counts_invalid';
            }
            $samples[$group] = ['requests' => $requests, 'errors' => $errors, 'rate_bps' => $requests === 0 ? null : round($errors * 10000 / $requests, 2)];
        }
        $identity = [$plan['id'], $service, $plan['current_wave']];
        $from = gmdate('Y-m-d H:i:s', $start);
        $to = gmdate('Y-m-d H:i:s', $end);
        $digest = hash('sha256', json_encode([$observation['source'], $start, $end, $samples], JSON_THROW_ON_ERROR));
        $previous = $this->store->one('SELECT receipt_digest FROM train_canary_metrics WHERE policy_id=? AND service_id=? AND wave=? AND window_start=?',
            [...$identity, $from]);
        if ($previous) return $previous['receipt_digest'] === $digest ? null : 'metric_window_conflict';
        if ($this->store->one('SELECT 1 FROM train_canary_metrics WHERE policy_id=? AND service_id=? AND wave=? AND window_start<? AND window_end>? LIMIT 1',
            [...$identity, $to, $from])) return 'metric_window_overlap';
        $samples += ['source' => $observation['source'], 'replicas' => ['candidate' => $observation['actual']['candidate_replicas'],
            'baseline' => $observation['actual']['baseline_replicas']]];
        $this->store->execute('INSERT INTO train_canary_metrics (policy_id,service_id,wave,window_start,window_end,samples,receipt_digest) VALUES (?,?,?,?,?,?,?)',
            [...$identity, $from, $to, json_encode($samples, JSON_THROW_ON_ERROR), $digest]);
        return null;
    }

    private function windowState(array $plan, int $service, int $now, ?string $diagnostic): array
    {
        $terms = $plan['policy'];
        $rows = $this->store->all('SELECT UNIX_TIMESTAMP(window_start) starts,UNIX_TIMESTAMP(window_end) ends,samples
            FROM train_canary_metrics WHERE policy_id=? AND service_id=? AND wave=? ORDER BY window_start DESC LIMIT ' . $terms['consecutive_windows'],
            [$plan['id'], $service, $plan['current_wave']]);
        if ($diagnostic === 'metric_window_conflict' || $diagnostic === 'metric_window_overlap') return ['waiting', $diagnostic];
        if ($rows === []) return ['waiting', $diagnostic ?? 'waiting_for_windows'];
        if ((int) $rows[0]['ends'] < $now - $terms['max_delay_seconds']) return ['waiting', 'metrics_arrived_late'];
        $recent = null;
        $verdict = null;
        foreach ($rows as $row) {
            if ($recent !== null && $recent !== (int) $row['ends']) return ['waiting', 'metric_window_gap'];
            $recent = (int) $row['starts'];
            $votes = TrainCanary::decode($row['samples'])['candidate'];
            if ($votes['requests'] < $terms['min_requests']) return ['waiting', 'candidate_sample_too_low'];
            $bad = $votes['errors'] * 10000 > $votes['requests'] * $terms['max_error_bps'];
            if ($verdict !== null && $verdict !== $bad) return ['waiting', 'observing_consecutive_windows'];
            $verdict = $bad;
        }
        if (count($rows) < $terms['consecutive_windows']) return ['waiting', 'observing_consecutive_windows'];
        return $verdict ? ['blocked', 'error_threshold_exceeded'] : ['allowed', 'healthy_windows'];
    }

    public static function fresh(Store $store, array $plan): bool
    {
        $latest = $store->all('SELECT service_id, MAX(window_end)>=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)) fresh
            FROM train_canary_metrics WHERE policy_id=? AND wave=? GROUP BY service_id',
            [-$plan['policy']['max_delay_seconds'], $plan['id'], $plan['current_wave']]);
        return count($latest) === count($plan['policy']['components']) && !in_array(0, array_column($latest, 'fresh'), true);
    }
}

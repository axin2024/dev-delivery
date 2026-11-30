<?php
declare(strict_types=1);

namespace DevDelivery;

final class CanaryRuntime
{
    public static function current(array $target): array
    {
        return self::snapshot((new TrainAdapter())->call('canary-current', $target), $target);
    }

    public static function snapshot(array $data, array $target): array
    {
        foreach (['scope', 'service', 'deployment_key'] as $field) {
            if (($data[$field] ?? null) !== $target[$field]) {
                throw new Problem(503, 'canary_runtime_identity_invalid');
            }
        }
        $result = [];
        foreach (['deployment_id', 'operation', 'candidate_digest', 'baseline_digest', 'traffic_bps', 'candidate_replicas', 'baseline_replicas'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new Problem(503, 'canary_runtime_missing_field', ['field' => $field]);
            }
            $result[$field] = $data[$field];
        }
        foreach (['deployment_id', 'operation'] as $field) {
            if ($result[$field] !== null && (!is_string($result[$field]) || !preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $result[$field]))) {
                throw new Problem(503, 'canary_runtime_identity_invalid');
            }
        }
        foreach (['candidate_digest', 'baseline_digest'] as $field) {
            if ($field === 'candidate_digest' && $result[$field] === null) continue;
            if (!is_string($result[$field]) || !preg_match('/\A[0-9a-f]{64}\z/', $result[$field])) {
                throw new Problem(503, 'canary_runtime_digest_invalid');
            }
        }
        foreach (['traffic_bps', 'candidate_replicas', 'baseline_replicas'] as $field) {
            if (!is_int($result[$field]) || $result[$field] < 0 || $result[$field] > 10000) {
                throw new Problem(503, 'canary_runtime_volume_invalid');
            }
        }
        if (($result['traffic_bps'] > 0 && ($result['deployment_id'] === null || $result['candidate_digest'] === null || $result['candidate_replicas'] === 0))
            || ($result['traffic_bps'] < 10000 && $result['baseline_replicas'] === 0)) {
            throw new Problem(503, 'canary_runtime_volume_invalid');
        }
        return $result;
    }

    public static function identity(array $observed): array
    {
        return array_intersect_key($observed, array_flip(['deployment_id', 'operation', 'candidate_digest', 'baseline_digest', 'traffic_bps']));
    }

    public static function verify(array $observed, array $expected, string $operation): bool
    {
        return $observed['operation'] === $operation && $observed['traffic_bps'] === $expected['traffic_bps']
            && $observed['candidate_digest'] === $expected['candidate_digest'] && $observed['baseline_digest'] === $expected['baseline_digest'];
    }
}

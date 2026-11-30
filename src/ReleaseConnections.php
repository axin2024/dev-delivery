<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class ReleaseConnections
{
    public function __construct(private Store $store, private Projects $projects, private Audit $audit) {}

    public function read(Actor $actor, int $project, int $service): array
    {
        $info = (new ReleaseServices($this->store, $this->projects, $this->audit))->read($actor, $project, $service);
        $connection = $this->connection($service);
        return ['service_id' => $service, 'owner_id' => $info['owner_id'], 'repository_id' => $info['repository_id'],
            'connection' => $connection, 'deploy' => TrainAdapter::configured() ? 'configured' : 'unconfigured',
            'metrics' => TrainAdapter::configured('metrics') ? 'configured' : 'unconfigured'];
    }

    public function configure(Actor $actor, int $project, int $service, array $input): array
    {
        $previous = Input::integer($input, 'revision', 0);
        $mapping = [self::key($input, 'ci_source'), self::key($input, 'deployment_key'), self::key($input, 'metric_key')];
        $checks = [];
        foreach (Input::list($input, 'required_checks', 1, 32) as $check) {
            $checks[] = self::key(['check' => $check], 'check');
        }
        $checks = array_values(array_unique($checks));
        sort($checks, SORT_STRING);
        return $this->store->transaction(function () use ($actor, $project, $service, $previous, $mapping, $checks): array {
            $this->projects->lockForApproval($actor, $project);
            $current = $this->read($actor, $project, $service);
            if ($current['owner_id'] !== $actor->accountId) {
                throw new Problem(403, 'service_owner_required');
            }
            if (($current['connection']['revision'] ?? 0) !== $previous) {
                throw new Problem(409, 'connection_revision_changed');
            }
            $this->store->execute('INSERT INTO release_service_connections
                (service_id,revision,ci_source,deployment_key,metric_key,required_checks,configured_by) VALUES (?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE revision=?,ci_source=?,deployment_key=?,metric_key=?,required_checks=?,configured_by=?,configured_at=UTC_TIMESTAMP(6)',
                [$service, $previous + 1, ...$mapping, json_encode($checks, JSON_THROW_ON_ERROR), $actor->accountId,
                    $previous + 1, ...$mapping, json_encode($checks, JSON_THROW_ON_ERROR), $actor->accountId]);
            $this->audit->record($actor, 'project', $project, 'release_connection_changed', ['service_id' => $service, 'revision' => $previous + 1]);
            return $this->read($actor, $project, $service);
        });
    }

    public function connection(int $service): ?array
    {
        $row = $this->store->one('SELECT revision,ci_source,deployment_key,metric_key,required_checks
            FROM release_service_connections WHERE service_id=?', [$service]);
        if ($row !== null) {
            $row['required_checks'] = json_decode($row['required_checks'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    public function proof(int $tenant, int $project, int $artifact, array $connection): array
    {
        $row = $this->store->one('SELECT a.id artifact_id,a.sha256 digest,b.provider_run_id,b.run_sequence,b.repository_id,b.status,
            s.commit_sha,r.provider_repository_id,b.id build_id,c.byte_length,SHA2(c.content,256) stored_digest,
            p.event_id,p.source,p.checks,p.artifact_digests
            FROM build_artifacts a JOIN build_runs b ON b.id=a.build_id JOIN git_snapshots s ON s.id=b.snapshot_id
            JOIN repositories r ON r.id=b.repository_id LEFT JOIN artifact_contents c ON c.artifact_id=a.id
            LEFT JOIN ci_build_evidence p ON p.build_id=b.id WHERE a.tenant_id=? AND a.project_id=? AND a.id=?',
            [$tenant, $project, $artifact]);
        if ($row === null || $row['source'] !== $connection['ci_source'] || $row['status'] !== 'passed' || $row['stored_digest'] !== $row['digest']) {
            throw new Problem(409, 'ci_artifact_unverified', ['artifact_id' => $artifact]);
        }
        $row['checks'] = json_decode($row['checks'], true, flags: JSON_THROW_ON_ERROR);
        $digests = json_decode($row['artifact_digests'], true, flags: JSON_THROW_ON_ERROR);
        $failed = array_values(array_filter($connection['required_checks'], fn ($name) => ($row['checks'][$name] ?? null) !== 'passed'));
        if ($failed !== [] || !in_array($row['digest'], $digests, true)) {
            throw new Problem(409, 'ci_artifact_unverified', ['artifact_id' => $artifact, 'failed_checks' => $failed]);
        }
        unset($row['stored_digest'], $row['artifact_digests']);
        return $row;
    }

    public static function key(array $input, string $field): string
    {
        $key = Input::string($input, $field, 128);
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,127}\z/', $key)) {
            throw new Problem(422, 'invalid_input', ['field' => $field]);
        }
        return $key;
    }

    public static function ingest(Store $store, int $build, string $event, array $input): void
    {
        $source = self::key($input, 'source');
        $checks = [];
        foreach (Input::list($input, 'checks', 1, 64) as $value) {
            if (!is_array($value)) throw new Problem(422, 'invalid_input', ['field' => 'checks']);
            $name = self::key($value, 'name');
            if (isset($checks[$name])) throw new Problem(422, 'duplicate_ci_check');
            $checks[$name] = Input::choice($value, 'status', ['passed', 'failed', 'skipped']);
        }
        ksort($checks, SORT_STRING);
        $digests = array_map(fn ($sha) => Input::sha256(['digest' => $sha], 'digest'), Input::list($input, 'artifact_digests', 1, 64));
        $digests = array_values(array_unique($digests));
        sort($digests, SORT_STRING);
        $row = $store->one('SELECT source,checks,artifact_digests FROM ci_build_evidence WHERE build_id=?', [$build]);
        if ($row !== null) {
            if ([$row['source'], json_decode($row['checks'], true), json_decode($row['artifact_digests'], true)] != [$source, $checks, $digests]) {
                throw new Problem(409, 'ci_evidence_conflict');
            }
            return;
        }
        $store->execute('INSERT INTO ci_build_evidence (build_id,event_id,source,checks,artifact_digests) VALUES (?,?,?,?,?)',
            [$build, $event, $source, json_encode((object) $checks, JSON_THROW_ON_ERROR), json_encode($digests, JSON_THROW_ON_ERROR)]);
    }
}

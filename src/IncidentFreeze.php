<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class IncidentFreeze
{
    public function __construct(private Store $store,private Projects $projects,private Audit $audit) {}

    public function hold(Actor $actor,int $project,int $incident,int $service,array $input):array
    {
        $owner=Input::integer($input,'recovery_owner',1);
        $reason=Input::string($input,'reason',600);
        return $this->store->transaction(function () use ($actor,$project,$incident,$service,$owner,$reason) {
            $this->projects->lockForRelease($actor,$project);
            $row=(new IncidentCommand($this->store,$this->projects,$this->audit))->row($actor,$project,$incident,true);
            if ($row['recovered_at']!==null) {throw new Problem(409,'incident_recovered');}
            if (!$row['impact_confirmed_by']) {throw new Problem(409,'impact_confirmation_required');}
            (new ReleaseServices($this->store,$this->projects,$this->audit))->read($actor,$project,$service);
            if ($this->projects->participant($actor,$project,$owner)->has(Actor::EXTERNAL_REVIEWER)) {throw new Problem(422,'internal_officer_required');}
            $old=$this->store->one('SELECT recovery_owner,reason FROM incident_freezes WHERE incident_id=? AND service_id=?',[$incident,$service]);
            if ($old && ($old['reason']!==$reason || $old['recovery_owner']!==$owner)) {throw new Problem(409,'service_freeze_already_recorded');}
            if (!$old) {
                $this->store->execute('INSERT INTO incident_freezes(incident_id,service_id,recovery_owner,approved_by,reason) VALUES(?,?,?,?,?)',[$incident,$service,$owner,$actor->accountId,$reason]);
                $this->audit->record($actor,'incident',$incident,'incident_service_frozen',['service_id'=>$service,'owner'=>$owner,'reason'=>$reason]);
            }
            return ['incident_id'=>$incident,'service_id'=>$service,'recovery_owner'=>$owner,'frozen'=>true];
        });
    }

    public function fix(Actor $actor,int $project,int $incident,int $service,array $input,bool $approve):array
    {
        $artifact=Input::integer($input,'artifact_id',1);
        $digest=Input::sha256($input,'digest');
        $sha=Input::string($input,'commit_sha',64,40);
        return $this->store->transaction(function () use ($actor,$project,$incident,$service,$artifact,$digest,$sha,$input,$approve) {
            $this->projects->lockForApproval($actor,$project);
            $row=(new IncidentCommand($this->store,$this->projects,$this->audit))->row($actor,$project,$incident,true);
            $target=$this->store->one('SELECT f.recovery_owner,s.repository_id,s.owner_id FROM incident_freezes f JOIN release_services s ON s.id=f.service_id WHERE f.incident_id=? AND f.service_id=?',[$incident,$service]);
            if (!$target || $row['recovered_at']!==null) {throw new Problem(409,'active_service_freeze_required');}
            if ($approve && !$actor->has('release_manager')) {throw new Problem(403,'project_release_manager_required');}
            if (!$approve && !in_array($actor->accountId,[$target['owner_id'],$target['recovery_owner']],true)) {throw new Problem(403,'recovery_owner_required');}
            $builds=new ReleaseConnections($this->store,$this->projects,$this->audit);
            $connection=$builds->connection($service)??throw new Problem(409,'verified_ci_connection_required');
            $proof=$builds->proof($actor->tenantId,$project,$artifact,$connection);
            if ($proof['repository_id']!==$target['repository_id'] || $proof['digest']!==$digest || $proof['commit_sha']!==$sha) {throw new Problem(409,'incident_artifact_mismatch');}
            $scope=[$incident,$service,$artifact];
            $prior=$this->store->one('SELECT proposed_by,approved_by,approval_reason FROM incident_hotfixes WHERE incident_id=? AND service_id=? AND artifact_id=?',$scope);
            if ($approve) {
                if (!$prior) {throw new Problem(409,'propose_hotfix_first');}
                if ($prior['proposed_by']===$actor->accountId) {throw new Problem(403,'independent_hotfix_approval_required');}
                $reason=Input::string($input,'reason',600);
                if ($prior['approved_by'] && ($prior['approved_by']!==$actor->accountId || $prior['approval_reason']!==$reason)) {throw new Problem(409,'hotfix_already_approved');}
                if (!$prior['approved_by']) {
                    $this->store->execute('UPDATE incident_hotfixes SET approved_by=?,approved_at=UTC_TIMESTAMP(6),approval_reason=? WHERE incident_id=? AND service_id=? AND artifact_id=?',[$actor->accountId,$reason,...$scope]);
                    $this->audit->record($actor,'incident',$incident,'incident_fix_approved',['service_id'=>$service,'build_id'=>$proof['build_id'],'commit_sha'=>$sha]);
                }
            } elseif (!$prior) {
                $this->store->execute('INSERT INTO incident_hotfixes(incident_id,service_id,artifact_id,commit_sha,digest,proposed_by,evidence) VALUES(?,?,?,?,?,?,?)',
                    [...$scope,$sha,$digest,$actor->accountId,json_encode($proof,JSON_THROW_ON_ERROR)]);
                $this->audit->record($actor,'incident',$incident,'incident_fix_proposed',['service_id'=>$service,'artifact_id'=>$artifact,'digest'=>$digest]);
            }
            return ['incident_id'=>$incident,'service_id'=>$service,'artifact_id'=>$artifact,'commit_sha'=>$sha,'digest'=>$digest,'approved'=>$approve || !empty($prior['approved_by'])];
        });
    }

    public static function blocking(Store $store,int $tenant,int $project,int $environment,int $service,int $artifact,string $digest):?int
    {
        $row=$store->one('SELECT i.id FROM service_incidents i JOIN incident_freezes f ON f.incident_id=i.id
            WHERE i.tenant_id=? AND i.project_id=? AND i.environment_id=? AND f.service_id=? AND i.recovered_at IS NULL
            AND NOT EXISTS(SELECT 1 FROM incident_hotfixes h WHERE h.incident_id=i.id AND h.service_id=f.service_id
            AND h.artifact_id=? AND h.digest=? AND h.approved_by IS NOT NULL) ORDER BY i.id LIMIT 1',[$tenant,$project,$environment,$service,$artifact,$digest]);
        return $row['id']??null;
    }

    public static function guard(Store $store,int $tenant,int $project,int $environment,int $service,int $artifact,string $digest):void
    {
        $blocked=self::blocking($store,$tenant,$project,$environment,$service,$artifact,$digest);
        if ($blocked!==null) {throw new Problem(409,'incident_service_frozen',['incident_id'=>$blocked,'service_id'=>$service]);}
    }

    public static function guardArtifact(Store $store,int $tenant,int $project,int $environment,int $artifact,string $digest):void
    {
        $services=$store->all('SELECT DISTINCT f.service_id FROM incident_freezes f JOIN service_incidents i ON i.id=f.incident_id
            JOIN release_services s ON s.id=f.service_id JOIN build_runs b ON b.tenant_id=s.tenant_id AND b.project_id=s.project_id AND b.repository_id=s.repository_id
            JOIN build_artifacts a ON a.build_id=b.id WHERE i.tenant_id=? AND i.project_id=? AND i.environment_id=? AND i.recovered_at IS NULL AND a.id=?',
            [$tenant,$project,$environment,$artifact]);
        foreach ($services as $service) {
            self::guard($store,$tenant,$project,$environment,$service['service_id'],$artifact,$digest);
        }
    }
}

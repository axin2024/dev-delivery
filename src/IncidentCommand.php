<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class IncidentCommand
{
    public function __construct(private Store $store,private Projects $projects,private Audit $audit) {}

    public function row(Actor $actor,int $project,int $id,bool $lock=false):array
    {
        $this->projects->view($actor,$project);
        return $this->store->one('SELECT i.*,s.name AS service_name,s.owner_id,e.name AS environment_name,UTC_TIMESTAMP() AS now_at
            FROM service_incidents i JOIN release_services s ON s.id=i.service_id JOIN environments e ON e.id=i.environment_id
            WHERE i.tenant_id=? AND i.project_id=? AND i.id=?'.($lock?' FOR UPDATE':''),[$actor->tenantId,$project,$id])??throw new Problem(404,'incident_not_found');
    }

    public function listing(Actor $actor,int $project,int $after,bool $handover):array
    {
        $this->projects->view($actor,$project);
        $scope=[$actor->tenantId,$project,$after];
        $filter='';
        if ($handover) {
            $filter=" AND i.recovered_at IS NULL AND EXISTS(SELECT 1 FROM incident_duty_shifts sh LEFT JOIN incident_duty_delegations d ON d.shift_id=sh.id
                AND d.starts_at<=UTC_TIMESTAMP() AND d.ends_at>UTC_TIMESTAMP() WHERE sh.service_id=i.service_id AND sh.starts_at<=UTC_TIMESTAMP()
                AND sh.ends_at>UTC_TIMESTAMP() AND COALESCE(d.delegate_id,sh.assignee_id)=?)";
            $scope[]=$actor->accountId;
        }
        $rows=$this->store->all('SELECT i.id,i.service_id,s.name AS service,i.environment_id,e.name AS environment,i.fingerprint,i.first_seen,i.last_seen,i.recovered_at,
            i.assigned_to,i.acknowledged_by,(SELECT COUNT(*) FROM incident_alert_events a WHERE a.incident_id=i.id) AS alert_count
            FROM service_incidents i JOIN release_services s ON s.id=i.service_id JOIN environments e ON e.id=i.environment_id
            WHERE i.tenant_id=? AND i.project_id=? AND i.id>?'.$filter.' ORDER BY i.id LIMIT 51',$scope);
        return ['items'=>array_slice($rows,0,50),'next_after'=>count($rows)>50?$rows[49]['id']:null];
    }

    public function detail(Actor $actor,int $project,int $id,int $after):array
    {
        $row=$this->row($actor,$project,$id);
        $row['impact_snapshot']=json_decode($row['impact_snapshot'],true,flags:JSON_THROW_ON_ERROR);
        $events=$this->store->all('SELECT id,event_key,occurred_at,received_at,payload_digest,raw_event FROM incident_alert_events WHERE incident_id=? AND id>? ORDER BY id LIMIT 51',[$id,$after]);
        $row['next_after']=count($events)>50?$events[49]['id']:null;
        $row['events']=array_slice($events,0,50);
        foreach ($row['events'] as &$event) {$event['raw_event']=json_decode($event['raw_event'],true,flags:JSON_THROW_ON_ERROR);}
        $row['notifications']=$this->store->all('SELECT shift_id,recipient_id,notified_at FROM incident_notifications WHERE incident_id=? ORDER BY notified_at,shift_id',[$id]);
        $row['confirmed_impact']=$this->store->one("SELECT actor_id,details,occurred_at FROM audit_events
            WHERE tenant_id=? AND object_type='incident' AND object_id=? AND action='impact_confirmed' ORDER BY id DESC LIMIT 1",[$actor->tenantId,$id]);
        if ($row['confirmed_impact']) {$row['confirmed_impact']['details']=TrainCanary::decode($row['confirmed_impact']['details']);}
        $row['freezes']=$this->store->all('SELECT service_id,recovery_owner,approved_by,reason,frozen_at FROM incident_freezes WHERE incident_id=? ORDER BY service_id',[$id]);
        $row['hotfixes']=$this->store->all('SELECT service_id,artifact_id,commit_sha,digest,proposed_by,approved_by,approved_at,approval_reason FROM incident_hotfixes WHERE incident_id=? ORDER BY service_id,artifact_id',[$id]);
        $row['notices']=$this->store->all('SELECT id,audience,phase,impact_type,next_update,internal_note,attachment_ref,published_at FROM incident_notices WHERE incident_id=? ORDER BY id',[$id]);
        $row['public_id']=$this->store->one('SELECT public_id FROM incident_public_pages WHERE incident_id=?',[$id])['public_id']??null;
        $row['recovery']=$this->store->one('SELECT verified_by,verified_at,reason,evidence FROM incident_recoveries WHERE incident_id=?',[$id]);
        if ($row['recovery']) {$row['recovery']['evidence']=TrainCanary::decode($row['recovery']['evidence']);}
        $row['duration_seconds']=$row['recovered_at']===null?null:strtotime($row['recovered_at'].' UTC')-strtotime($row['first_seen'].' UTC');
        $row['followups']=$this->store->all('SELECT f.id,f.title,f.owner_id,f.due_at,f.verified_build,f.verified_by,f.verified_at,b.repository_id,b.snapshot_id
            FROM incident_followups f LEFT JOIN build_runs b ON b.id=f.verified_build WHERE f.incident_id=? ORDER BY f.due_at,f.id',[$id]);
        return $row;
    }

    public function acknowledge(Actor $actor,int $project,int $id):array
    {
        return $this->store->transaction(function () use ($actor,$project,$id) {
            $row=$this->row($actor,$project,$id,true);
            if ($row['recovered_at']!==null) {throw new Problem(409,'incident_recovered');}
            $duty=(new IncidentDuty($this->store,$this->projects,$this->audit))->active($actor->tenantId,$project,$row['service_id'],$row['now_at']);
            if (($duty['officer_id']??null)!==$actor->accountId) {throw new Problem(403,'current_duty_required');}
            if ($row['acknowledged_by']!==$actor->accountId) {
                $this->store->execute('UPDATE service_incidents SET acknowledged_by=?,assigned_to=?,acknowledged_at=UTC_TIMESTAMP(6) WHERE id=?',
                    [$actor->accountId,$actor->accountId,$id]);
                $this->audit->record($actor,'incident',$id,'incident_acknowledged',['shift_id'=>$duty['shift_id'],'previous_officer'=>$row['acknowledged_by']]);
            }
            return ['incident_id'=>$id,'officer_id'=>$actor->accountId,'shift_id'=>$duty['shift_id']];
        });
    }

    public function impact(Actor $actor,int $project,int $id,array $input):array
    {
        $summary=Input::string($input,'impact',600);
        return $this->store->transaction(function () use ($actor,$project,$id,$summary) {
            $this->projects->lockForRelease($actor,$project);
            $row=$this->row($actor,$project,$id,true);
            if ($row['recovered_at']!==null) {throw new Problem(409,'incident_recovered');}
            if ($row['impact_statement']!==$summary || $row['impact_confirmed_by']!==$actor->accountId) {
                $this->store->execute('UPDATE service_incidents SET impact_statement=?,impact_confirmed_by=? WHERE id=?',[$summary,$actor->accountId,$id]);
                $this->audit->record($actor,'incident',$id,'impact_confirmed',['impact'=>$summary,'snapshot'=>TrainCanary::decode($row['impact_snapshot'])]);
            }
            return ['incident_id'=>$id,'impact'=>$summary,'confirmed_by'=>$actor->accountId];
        });
    }
}

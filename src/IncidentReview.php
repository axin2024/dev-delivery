<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class IncidentReview
{
    private IncidentCommand $command;

    public function __construct(private Store $store,private Projects $projects,private Audit $audit)
    {
        $this->command=new IncidentCommand($store,$projects,$audit);
    }

    public function publish(Actor $actor,int $project,int $id,array $input):array
    {
        $ref=Input::slug($input,'reference');
        $audience=Input::choice($input,'audience',['internal','public']);
        $phase=Input::choice($input,'phase',['investigating','mitigated','restored']);
        $impact=Input::choice($input,'impact_type',['errors','slow','unavailable','normal']);
        $next=$phase==='restored'?null:TrainReadiness::instant($input,'next_update');
        $note=$audience==='internal'?Input::string($input,'internal_note',2000):null;
        $attachment=$audience==='internal' && isset($input['attachment_ref'])?Input::string($input,'attachment_ref',240):null;
        return $this->store->transaction(function () use ($actor,$project,$id,$ref,$audience,$phase,$impact,$next,$note,$attachment) {
            $this->projects->lockForRelease($actor,$project);
            $row=$this->command->row($actor,$project,$id,true);
            $prior=$this->store->one('SELECT id,audience,phase,impact_type,next_update,internal_note,attachment_ref FROM incident_notices WHERE incident_id=? AND reference=?',[$id,$ref]);
            $terms=[$audience,$phase,$impact,$next,$note,$attachment];
            if ($prior) {
                $notice=array_shift($prior);
                if (array_values($prior)!==$terms) {throw new Problem(409,'incident_notice_conflict');}
            } else {
                if (!$row['impact_confirmed_by'] || ($phase==='restored')!==($row['recovered_at']!==null) || ($phase==='restored')!==($impact==='normal')) {throw new Problem(409,'notice_phase_unavailable');}
                if ($next!==null && $next<=$row['now_at']) {throw new Problem(422,'next_update_must_be_future');}
                $notice=$this->store->insert('INSERT INTO incident_notices(incident_id,reference,audience,phase,impact_type,next_update,internal_note,attachment_ref,published_by)
                    VALUES(?,?,?,?,?,?,?,?,?)',[$id,$ref,...$terms,$actor->accountId]);
                $this->audit->record($actor,'incident',$id,'incident_notice_published',['notice_id'=>$notice,'audience'=>$audience,'phase'=>$phase]);
            }
            $public=null;
            if ($audience==='public') {
                $public=$this->store->one('SELECT public_id FROM incident_public_pages WHERE incident_id=?',[$id])['public_id']??null;
                if ($public===null) {
                    $public=bin2hex(random_bytes(16));
                    $this->store->execute('INSERT INTO incident_public_pages(incident_id,public_id) VALUES(?,?)',[$id,$public]);
                }
            }
            return ['notice_id'=>$notice,'public_id'=>$public];
        });
    }

    public function publicView(string $public):array
    {
        return $this->store->one("SELECT s.name AS service,n.phase,n.impact_type,n.next_update FROM incident_public_pages page
            JOIN service_incidents i ON i.id=page.incident_id JOIN release_services s ON s.id=i.service_id JOIN incident_notices n ON n.incident_id=i.id
            WHERE page.public_id=? AND n.audience='public' ORDER BY n.id DESC LIMIT 1",[$public])??throw new Problem(404,'status_page_not_found');
    }

    public function restore(Actor $actor,int $project,int $id,array $input):array
    {
        $reason=Input::string($input,'reason',600);
        return $this->store->transaction(function () use ($actor,$project,$id,$reason) {
            $this->projects->lockForRelease($actor,$project);
            $row=$this->command->row($actor,$project,$id,true);
            if ($row['recovered_at']!==null) {
                $prior=$this->store->one('SELECT reason FROM incident_recoveries WHERE incident_id=?',[$id]);
                if ($reason!==$prior['reason']) {throw new Problem(409,'recovery_already_recorded');}
                return ['incident_id'=>$id,'recovered_at'=>$row['recovered_at']];
            }
            $freezes=$this->store->all('SELECT service_id,frozen_at FROM incident_freezes WHERE incident_id=? ORDER BY service_id',[$id]);
            if (!$freezes) {throw new Problem(409,'service_recovery_plan_required');}
            $proof=[];$recovered=$row['first_seen'];
            foreach ($freezes as $target) {
                $verified=$this->verifiedFix($row,$target);
                $proof[]=$verified;
                $recovered=max($recovered,substr($verified['windows'][0]['window_end'],0,19));
            }
            if ($recovered<$row['last_seen']) {throw new Problem(409,'alerts_after_recovery_windows');}
            $this->store->execute('INSERT INTO incident_recoveries(incident_id,verified_by,evidence,reason) VALUES(?,?,?,?)',[$id,$actor->accountId,json_encode($proof,JSON_THROW_ON_ERROR),$reason]);
            $this->store->execute('UPDATE service_incidents SET recovered_at=? WHERE id=?',[$recovered,$id]);
            $this->audit->record($actor,'incident',$id,'incident_recovery_verified',['recovered_at'=>$recovered]);
            return ['incident_id'=>$id,'recovered_at'=>$recovered];
        });
    }

    private function verifiedFix(array $incident,array $target):array
    {
        $service=$target['service_id'];
        $action=$this->store->one("SELECT a.id,a.policy_id,a.wave,a.kind,a.receipt,a.expected,a.verified_at,p.policy,p.state,p.gate,p.current_wave
            FROM train_canary_actions a JOIN train_canary_policies p ON p.id=a.policy_id JOIN release_trains t ON t.id=p.train_id
            WHERE p.tenant_id=? AND p.project_id=? AND t.production_id=? AND a.service_id=? AND a.state='verified'
            ORDER BY a.verified_at DESC,a.id DESC LIMIT 1",[$incident['tenant_id'],$incident['project_id'],$incident['environment_id'],$service]);
        if (!$action || $action['kind']!=='deploy' || $action['wave']!==$action['current_wave'] || !in_array($action['state'],['running','completed'],true)) {
            throw new Problem(409,'verified_recovery_deployment_required',['service_id'=>$service]);
        }
        $expected=TrainCanary::decode($action['expected']);
        $approval=$this->store->one('SELECT commit_sha,approved_at FROM incident_hotfixes WHERE incident_id=? AND service_id=? AND artifact_id=? AND digest=? AND approved_at<=?',
            [$incident['id'],$service,$expected['artifact_id'],$expected['to']['candidate_digest'],$action['verified_at']]);
        if (!$approval) {throw new Problem(409,'approved_incident_deployment_required');}
        if ($action['gate']!=='allowed') {throw new Problem(409,'two_healthy_windows_required');}
        $terms=TrainCanary::decode($action['policy']);
        $windows=$this->store->all('SELECT window_start,window_end,samples,receipt_digest,window_end>=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)) AS fresh FROM train_canary_metrics
            WHERE policy_id=? AND service_id=? AND wave=? AND window_start>=? ORDER BY window_start DESC LIMIT 2',
            [-$terms['max_delay_seconds'],$action['policy_id'],$service,$action['wave'],$action['verified_at']]);
        if (count($windows)!==2 || !$windows[0]['fresh'] || $windows[0]['window_start']!==$windows[1]['window_end']) {throw new Problem(409,'two_healthy_windows_required');}
        foreach ($windows as &$window) {
            $sample=TrainCanary::decode($window['samples'])['candidate'];
            if ($sample['requests']<$terms['min_requests'] || $sample['errors']*10000>$sample['requests']*$terms['max_error_bps']) {throw new Problem(409,'two_healthy_windows_required');}
            unset($window['fresh']);$window['samples']=$sample;
        }
        $actual=CanaryRuntime::current($expected['target']);
        $receipt=TrainCanary::decode($action['receipt'])['observed'];
        if ($actual['deployment_id']!==$receipt['deployment_id'] || !CanaryRuntime::verify($actual,$expected['to'],$receipt['operation'])) {throw new Problem(409,'incident_runtime_changed');}
        return ['service_id'=>$service,'action_id'=>$action['id'],'artifact_id'=>$expected['artifact_id'],'commit_sha'=>$approval['commit_sha'],'observed'=>$actual,'windows'=>$windows];
    }

    public function task(Actor $actor,int $project,int $id,array $input):array
    {
        $ref=Input::slug($input,'reference');
        $title=Input::string($input,'title',200);
        $owner=Input::integer($input,'owner_id',1);
        $due=TrainReadiness::instant($input,'due_at');
        return $this->store->transaction(function () use ($actor,$project,$id,$ref,$title,$owner,$due) {
            $this->projects->lockForRelease($actor,$project);
            $row=$this->command->row($actor,$project,$id,true);
            if (!$row['recovered_at']) {throw new Problem(409,'postmortem_requires_recovery');}
            $this->projects->assertParticipant($actor,$project,$owner);
            $existing=$this->store->one('SELECT id,title,owner_id,due_at FROM incident_followups WHERE incident_id=? AND reference=?',[$id,$ref]);
            if ($existing) {
                if ([$existing['title'],$existing['owner_id'],$existing['due_at']]!==[$title,$owner,$due]) {throw new Problem(409,'incident_followup_conflict');}
                return ['id'=>$existing['id']];
            }
            if ($due<=$row['now_at']) {throw new Problem(422,'followup_due_in_past');}
            $task=$this->store->insert('INSERT INTO incident_followups(incident_id,reference,title,owner_id,due_at) VALUES(?,?,?,?,?)',[$id,$ref,$title,$owner,$due]);
            $this->audit->record($actor,'incident',$id,'incident_followup_opened',['followup_id'=>$task,'owner_id'=>$owner]);
            return ['id'=>$task];
        });
    }

    public function verifyTask(Actor $actor,int $project,int $id,int $task,array $input):array
    {
        $build=Input::integer($input,'build_id',1);
        return $this->store->transaction(function () use ($actor,$project,$id,$task,$build) {
            $incident=$this->command->row($actor,$project,$id,true);
            $record=$this->store->one('SELECT owner_id,verified_build FROM incident_followups WHERE incident_id=? AND id=? FOR UPDATE',[$id,$task])??throw new Problem(404,'followup_not_found');
            if ($record['owner_id']!==$actor->accountId) {throw new Problem(403,'followup_owner_required');}
            if ($record['verified_build']!==null && $record['verified_build']!==$build) {throw new Problem(409,'followup_already_verified');}
            $proof=$this->store->one("SELECT b.id,s.commit_sha FROM build_runs b JOIN git_snapshots s ON s.id=b.snapshot_id WHERE b.tenant_id=? AND b.project_id=?
                AND b.id=? AND b.status='passed' AND EXISTS(SELECT 1 FROM incident_freezes f JOIN release_services r ON r.id=f.service_id
                WHERE f.incident_id=? AND r.repository_id=b.repository_id)",[$incident['tenant_id'],$project,$build,$id]);
            if (!$proof) {throw new Problem(409,'verified_incident_build_required');}
            if (!$record['verified_build']) {
                $this->store->execute('UPDATE incident_followups SET verified_build=?,verified_by=?,verified_at=UTC_TIMESTAMP(6) WHERE id=?',[$build,$actor->accountId,$task]);
                $this->audit->record($actor,'incident',$id,'incident_followup_verified',['followup_id'=>$task,'build_id'=>$build,'commit_sha'=>$proof['commit_sha']]);
            }
            return ['followup_id'=>$task,'build_id'=>$build,'commit_sha'=>$proof['commit_sha']];
        });
    }
}

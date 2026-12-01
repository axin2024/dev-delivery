<?php
declare(strict_types=1);

namespace DevDelivery;

use JsonException;

final readonly class IncidentAlerts
{
    public function __construct(private Store $store,private Projects $projects,private Audit $audit) {}

    public function configure(Actor $actor,int $project,int $service,int $environment,array $input):array
    {
        $revision=Input::integer($input,'revision',0);
        return $this->store->transaction(function () use ($actor,$project,$service,$environment,$revision) {
            $this->projects->lockForApproval($actor,$project);
            $registered=(new ReleaseServices($this->store,$this->projects,$this->audit))->read($actor,$project,$service);
            if ($registered['owner_id']!==$actor->accountId && !$actor->has('release_manager')) {throw new Problem(403,'service_owner_required');}
            $scope=[$actor->tenantId,$project,$service,$environment];
            if (!$this->store->one('SELECT id FROM environments WHERE tenant_id=? AND project_id=? AND id=?',[$actor->tenantId,$project,$environment])) {throw new Problem(404,'environment_not_found');}
            $prior=$this->store->one('SELECT id,revision FROM incident_alert_sources WHERE tenant_id=? AND project_id=? AND service_id=? AND environment_id=? FOR UPDATE',$scope);
            if (($prior['revision']??0)!==$revision) {throw new Problem(409,'alert_source_revision_changed',['current'=>$prior['revision']??0]);}
            $token=bin2hex(random_bytes(32));
            $hash=hash('sha256',$token);
            if ($prior) {
                $id=$prior['id'];
                $this->store->execute('UPDATE incident_alert_sources SET revision=revision+1,token_hash=? WHERE id=?',[$hash,$id]);
            } else {
                $id=$this->store->insert('INSERT INTO incident_alert_sources(tenant_id,project_id,service_id,environment_id,token_hash,revision) VALUES(?,?,?,?,?,1)',[...$scope,$hash]);
            }
            $this->audit->record($actor,'project',$project,'incident_source_configured',['source_id'=>$id,'revision'=>$revision+1]);
            return ['source_id'=>$id,'revision'=>$revision+1,'bearer_token'=>$token,'path'=>'/api/connectors/incident-alerts'];
        });
    }

    private function snapshot(int $tenant,int $project,int $environment,string $instant):array
    {
        // The catalog audit stores the complete parent set for each successful edit.
        $scope=[$tenant,$project,$instant];
        $events=$this->store->all("SELECT action,details FROM audit_events WHERE tenant_id=? AND object_type='project' AND object_id=? AND occurred_at<=?
            AND action IN ('release_service_registered','release_service_dependencies') ORDER BY occurred_at,id",$scope);
        $nodes=[];
        foreach ($events as $event) {
            $change=json_decode($event['details'],true,flags:JSON_THROW_ON_ERROR);
            $id=$change['service_id'];
            if ($event['action']==='release_service_registered') {$nodes[$id]=['service_id'=>$id,'owner_id'=>$change['owner_id'],'upstream_ids'=>[],'deployment'=>null];}
            elseif (isset($nodes[$id])) {$nodes[$id]['upstream_ids']=$change['change']['upstream_ids'];}
        }
        $runtimeScope=[$tenant,$project,$environment,$instant];
        $operations=" FROM train_target_operations o JOIN train_executions x ON x.id=o.execution_id JOIN train_waves w ON w.id=x.wave_id
            JOIN train_wave_plans p ON p.id=w.plan_id JOIN release_trains t ON t.id=p.train_id ";
        $source=" WHERE t.tenant_id=? AND t.project_id=? AND t.production_id=? ";
        $actions=$this->store->all("SELECT o.id,o.service_id,'node' AS source,o.node,o.receipt,o.applied_at AS verified_at".$operations.$source.
            "AND o.state='done' AND o.applied_at<=?
            UNION ALL SELECT r.id,o.service_id,'restore',o.node,r.receipt,r.verified_at".$operations.
            "JOIN train_recovery_items r ON r.target_operation=o.id ".$source."AND r.verified_at<=?
            UNION ALL SELECT a.id,a.service_id,'canary',NULL,a.receipt,a.verified_at FROM train_canary_actions a JOIN train_canary_policies p ON p.id=a.policy_id
            JOIN release_trains t ON t.id=p.train_id WHERE p.tenant_id=? AND p.project_id=? AND t.production_id=? AND a.state='verified' AND a.verified_at<=?
            ORDER BY verified_at,id",array_merge($runtimeScope,$runtimeScope,$runtimeScope));
        foreach ($actions as $action) {
            if (!isset($nodes[$action['service_id']])) {continue;}
            $receipt=json_decode($action['receipt'],true,flags:JSON_THROW_ON_ERROR);
            if ($action['source']==='canary') {
                $actual=$receipt['observed'];
            } else {
                $actual=['node'=>$action['node'],'operation'=>$receipt['operation'],'digest'=>$receipt['digest']];
                $nodes[$action['service_id']]['node_versions'][$action['node']]=$actual;
            }
            $nodes[$action['service_id']]['deployment']=['source'=>$action['source'],'action_id'=>$action['id'],'verified_at'=>$action['verified_at'],'runtime'=>$actual];
        }
        return ['as_of'=>$instant,'services'=>array_values($nodes)];
    }

    public function receive(string $authorization,string $raw):array
    {
        if (!preg_match('/^Bearer ([0-9a-f]{64})$/D',$authorization,$matches)) {throw new Problem(401,'alert_source_unauthorized');}
        $hash=hash('sha256',$matches[1]);
        $source=$this->store->one('SELECT tenant_id,project_id FROM incident_alert_sources WHERE token_hash=?',[$hash]);
        if (!$source) {throw new Problem(401,'alert_source_unauthorized');}
        try {$input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);} catch (JsonException) {throw new Problem(400,'invalid_json');}
        if (!is_array($input) || array_is_list($input)) {throw new Problem(422,'alert_object_required');}
        $key=ReleaseConnections::key($input,'event_id');
        $fingerprint=ReleaseConnections::key($input,'fingerprint');
        $when=TrainReadiness::instant($input,'occurred_at');
        Input::string($input,'metric',128);
        $digest=hash('sha256',$raw);
        return $this->store->transaction(function () use ($source,$hash,$key,$fingerprint,$when,$digest,$raw) {
            $tenant=$source['tenant_id'];$project=$source['project_id'];
            $this->store->one('SELECT id FROM projects WHERE tenant_id=? AND id=? FOR UPDATE',[$tenant,$project]);
            $trusted=$this->store->one('SELECT id,service_id,environment_id,UTC_TIMESTAMP() AS now_at FROM incident_alert_sources WHERE token_hash=? FOR SHARE',[$hash])
                ??throw new Problem(401,'alert_source_unauthorized');
            $prior=$this->store->one('SELECT id,incident_id,payload_digest FROM incident_alert_events WHERE source_id=? AND event_key=?',[$trusted['id'],$key]);
            if ($prior) {
                if ($prior['payload_digest']!==$digest) {throw new Problem(409,'alert_id_reused');}
                return ['incident_id'=>$prior['incident_id'],'event_id'=>$prior['id'],'replayed'=>true];
            }
            if ($when>$trusted['now_at']) {throw new Problem(422,'alert_in_future');}
            $service=$trusted['service_id'];$environment=$trusted['environment_id'];
            $scope=[$tenant,$project,$service,$environment,$fingerprint];
            $target=$this->store->one('SELECT id,recovered_at,first_seen FROM service_incidents WHERE tenant_id=? AND project_id=? AND service_id=? AND environment_id=? AND fingerprint=?
                AND (recovered_at IS NULL OR recovered_at>=?) ORDER BY recovered_at IS NULL,recovered_at,id LIMIT 1 FOR UPDATE',[...$scope,$when]);
            if ($target) {
                $id=$target['id'];
                if ($when<$target['first_seen']) {
                    $snapshot=$this->snapshot($tenant,$project,$environment,$when);
                    $this->store->execute('UPDATE service_incidents SET first_seen=?,impact_snapshot=? WHERE id=?',[$when,json_encode($snapshot,JSON_THROW_ON_ERROR),$id]);
                }
                $this->store->execute('UPDATE service_incidents SET last_seen=GREATEST(last_seen,?) WHERE id=?',[$when,$id]);
            } else {
                $duty=(new IncidentDuty($this->store,$this->projects,$this->audit))->active($tenant,$project,$service,$trusted['now_at']);
                $snapshot=$this->snapshot($tenant,$project,$environment,$when);
                $id=$this->store->insert('INSERT INTO service_incidents(tenant_id,project_id,service_id,environment_id,fingerprint,first_seen,last_seen,impact_snapshot,assigned_to)
                    VALUES(?,?,?,?,?,?,?,?,?)',[...$scope,$when,$when,json_encode($snapshot,JSON_THROW_ON_ERROR),$duty['officer_id']??null]);
                if ($duty) {
                    $this->store->execute('INSERT INTO incident_notifications(incident_id,shift_id,recipient_id) VALUES(?,?,?)',[$id,$duty['shift_id'],$duty['officer_id']]);
                }
                $this->audit->recordFor($tenant,null,'incident',$id,'incident_opened',['first_seen'=>$when,'source_id'=>$trusted['id'],'officer_id'=>$duty['officer_id']??null]);
            }
            $event=$this->store->insert('INSERT INTO incident_alert_events(source_id,incident_id,event_key,occurred_at,payload_digest,raw_event) VALUES(?,?,?,?,?,?)',
                [$trusted['id'],$id,$key,$when,$digest,$raw]);
            return ['incident_id'=>$id,'event_id'=>$event,'replayed'=>false];
        });
    }
}

<?php
declare(strict_types=1);

namespace DevDelivery;

final readonly class IncidentDuty
{
    public function __construct(private Store $store,private Projects $projects,private Audit $audit) {}

    public function plan(Actor $actor,int $project,int $service,array $input,?int $shift=null):array
    {
        $begin=TrainReadiness::instant($input,'starts_at');
        $end=TrainReadiness::instant($input,'ends_at');
        $officer=Input::integer($input,'officer_id',1);
        if ($end<=$begin) {throw new Problem(422,'invalid_duty_window');}
        return $this->store->transaction(function () use ($actor,$project,$service,$shift,$begin,$end,$officer) {
            $this->projects->lockForApproval($actor,$project);
            $scope=[$actor->tenantId,$project,$service];
            $entity=$this->store->one('SELECT owner_id FROM release_services WHERE tenant_id=? AND project_id=? AND id=? FOR UPDATE',$scope)
                ??throw new Problem(404,'service_not_found');
            if ($actor->accountId!==$entity['owner_id'] && !$actor->has('release_manager')) {throw new Problem(403,'service_owner_required');}
            $person=$this->projects->participant($actor,$project,$officer);
            if ($person->has(Actor::EXTERNAL_REVIEWER)) {throw new Problem(422,'internal_officer_required');}
            if ($shift===null) {
                $prior=$this->store->one('SELECT id,assignee_id AS officer,starts_at,ends_at FROM incident_duty_shifts WHERE tenant_id=? AND project_id=?
                    AND service_id=? AND starts_at<? AND ends_at>? ORDER BY starts_at LIMIT 1',[...$scope,$end,$begin]);
            } else {
                $parent=$this->store->one('SELECT starts_at,ends_at,assignee_id FROM incident_duty_shifts WHERE tenant_id=? AND project_id=? AND service_id=? AND id=?',[...$scope,$shift])
                    ??throw new Problem(404,'duty_shift_not_found');
                if ($begin<$parent['starts_at'] || $end>$parent['ends_at'] || $officer===$parent['assignee_id']) {throw new Problem(422,'invalid_duty_delegation');}
                $prior=$this->store->one('SELECT id,delegate_id AS officer,starts_at,ends_at FROM incident_duty_delegations WHERE tenant_id=? AND project_id=?
                    AND shift_id=? AND starts_at<? AND ends_at>? ORDER BY starts_at LIMIT 1',[$actor->tenantId,$project,$shift,$end,$begin]);
            }
            if ($prior) {
                if ($prior['officer']!==$officer || $prior['starts_at']!==$begin || $prior['ends_at']!==$end) {throw new Problem(409,'duty_window_overlap',['id'=>$prior['id']]);}
                return ['id'=>$prior['id']];
            }
            if ($shift===null) {
                $id=$this->store->insert('INSERT INTO incident_duty_shifts(tenant_id,project_id,service_id,assignee_id,starts_at,ends_at,created_by)
                    VALUES(?,?,?,?,?,?,?)',[...$scope,$officer,$begin,$end,$actor->accountId]);
            } else {
                $id=$this->store->insert('INSERT INTO incident_duty_delegations(tenant_id,project_id,shift_id,delegate_id,starts_at,ends_at,created_by)
                    VALUES(?,?,?,?,?,?,?)',[$actor->tenantId,$project,$shift,$officer,$begin,$end,$actor->accountId]);
            }
            $this->audit->record($actor,'project',$project,'incident_duty_scheduled',['service_id'=>$service,'shift_id'=>$shift??$id,'officer_id'=>$officer,'starts_at'=>$begin,'ends_at'=>$end]);
            return ['id'=>$id];
        });
    }

    public function active(int $tenant,int $project,int $service,string $when):?array
    {
        return $this->store->one('SELECT s.id AS shift_id,s.assignee_id,d.id AS delegation_id,COALESCE(d.delegate_id,s.assignee_id) AS officer_id
            FROM incident_duty_shifts s LEFT JOIN incident_duty_delegations d ON d.shift_id=s.id AND d.starts_at<=? AND d.ends_at>?
            WHERE s.tenant_id=? AND s.project_id=? AND s.service_id=? AND s.starts_at<=? AND s.ends_at>?',[$when,$when,$tenant,$project,$service,$when,$when]);
    }

    public function roster(Actor $actor,int $project,int $service,int $after):array
    {
        (new ReleaseServices($this->store,$this->projects,$this->audit))->read($actor,$project,$service);
        $rows=$this->store->all('SELECT s.id,s.assignee_id,a.name,s.starts_at,s.ends_at FROM incident_duty_shifts s JOIN accounts a ON a.tenant_id=s.tenant_id AND a.id=s.assignee_id
            WHERE s.tenant_id=? AND s.project_id=? AND s.service_id=? AND s.id>? ORDER BY s.id LIMIT 51',[$actor->tenantId,$project,$service,$after]);
        $items=array_slice($rows,0,50);
        foreach ($items as &$item) {
            $item['delegations']=$this->store->all('SELECT d.id,d.delegate_id,a.name,d.starts_at,d.ends_at FROM incident_duty_delegations d JOIN accounts a ON a.tenant_id=d.tenant_id AND a.id=d.delegate_id
                WHERE d.tenant_id=? AND d.project_id=? AND d.shift_id=? ORDER BY d.starts_at',[$actor->tenantId,$project,$item['id']]);
        }
        return ['items'=>$items,'next_after'=>count($rows)>50?$items[49]['id']:null];
    }
}

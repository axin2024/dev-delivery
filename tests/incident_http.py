"""Deliver raw alert messages into a project and hand an open incident across midnight."""
from concurrent.futures import ThreadPoolExecutor
import json
import subprocess
import sys
from urllib.error import HTTPError
from urllib.request import Request, urlopen

from baselines_http import member
from release_services_http import run as setup


def clock(at):
    subprocess.run(["php","tests/incident-clock.php",at],check=True)


def send(origin,source,event,status=200):
    raw=json.dumps(event,ensure_ascii=False).encode()
    req=Request(origin+source["path"],data=raw,headers={"Content-Type":"application/json","Authorization":"Bearer "+source["bearer_token"]})
    try:
        response=urlopen(req,timeout=12)
    except HTTPError as error:
        response=error
    with response:
        result=json.load(response)
        assert response.status==status,(response.status,result)
        return result


def run(origin):
    clock("2027-03-01T10:00:00Z")
    tenant,secret,admin,product,engineer,release,base,services,pins,repos=setup(origin)
    incoming,uid=member(admin,origin,tenant,secret,"tester")
    product.call(f"{base}/members/{uid}","PUT",{"enabled":True})
    owner=engineer.call("/api/session")["actor"]["account_id"]
    manager=release.call("/api/session")["actor"]["account_id"]
    first=base+f"/release-services/{services[0]}"
    duty=first+"/duty"
    s1=dict(officer_id=owner,starts_at="2027-03-01T16:00:00Z",ends_at="2027-03-02T00:00:00Z")
    one=engineer.call(duty,"POST",s1,201)["id"]
    assert engineer.call(duty,"POST",s1,201)["id"]==one
    assert engineer.call(duty,"POST",dict(s1,officer_id=uid),409)["error"]=="duty_window_overlap"
    s2=dict(officer_id=uid,starts_at=s1["ends_at"],ends_at="2027-03-02T08:00:00Z")
    two=engineer.call(duty,"POST",s2,201)["id"]
    engineer.call(f"{duty}/{two}/delegations","POST",dict(officer_id=manager,starts_at="2027-03-02T01:00:00Z",ends_at="2027-03-02T02:00:00Z"),201)
    assert [s["id"] for s in incoming.call(duty)["items"]]==[one,two]
    def create_source(stage):
        env=release.call(base+"/environments","POST",dict(code=stage,name=stage,stage=stage),201)["id"]
        return env,engineer.call(first+f"/alert-sources/{env}","POST",{"revision":0},201)
    prod,prod_source=create_source("production")
    stage,stage_source=create_source("staging")
    clock("2027-03-01T23:57:00Z")
    def payload(index):
        return dict(fingerprint="checkout-timeout",event_id="check-"+str(index),occurred_at="2027-03-01T23:55:00Z",
            metric="checkout-error-rate",impact="Checkout timeout",details={"ticket_attachment":"internal-ticket-5"})
    with ThreadPoolExecutor(5) as batch:
        rows=list(batch.map(lambda n:send(origin,prod_source,payload(n)),range(10)))
    incident=rows[0]["incident_id"]
    assert {r["incident_id"] for r in rows}=={incident}
    assert send(origin,prod_source,payload(0))["replayed"]
    assert send(origin,prod_source,dict(payload(0),metric="different"),409)["error"]=="alert_id_reused"
    different=send(origin,stage_source,payload(0))["incident_id"]
    assert different!=incident
    path=base+f"/incidents/{incident}"
    log=engineer.call(path)
    assert len(log["events"])==10 and len(log["notifications"])==1 and log["notifications"][0]["recipient_id"]==owner
    assert all(e["raw_event"]["details"]["ticket_attachment"]=="internal-ticket-5" for e in log["events"])
    assert engineer.call(path+"/acknowledge","POST")["officer_id"]==owner
    clock("2027-03-02T00:00:00Z")
    assert engineer.call(base+"/incidents/handover")["items"]==[]
    assert incident in [i["id"] for i in incoming.call(base+"/incidents/handover")["items"]]
    assert incoming.call(path+"/acknowledge","POST")["shift_id"]==two
    assert engineer.call(path+"/acknowledge","POST",status=403)["error"]=="current_duty_required"
    observed=release.call(path+"/impact","PUT",{"impact":"只影响结算接口"})
    assert observed["confirmed_by"]==manager
    snapshot=release.call(path)["impact_snapshot"]
    assert {s["service_id"]:s["upstream_ids"] for s in snapshot["services"]}=={services[0]:[services[2]],services[1]:[services[2]],services[2]:[]}
    clock("2027-03-02T01:30:00Z")
    assert incoming.call(base+"/incidents/handover")["items"]==[]
    assert release.call(path+"/acknowledge","POST")["officer_id"]==manager
    freeze=path+f"/services/{services[0]}/freeze"
    hold=dict(recovery_owner=owner,reason="等待结算服务的修复构建")
    assert engineer.call(freeze,"POST",hold,403)["error"]=="project_release_manager_required"
    assert release.call(freeze,"POST",hold)["frozen"]
    assert len(release.call(path)["freezes"])==1 and not release.call(base+f"/incidents/{different}")["freezes"]
    assert release.call(path+"/restore","POST",dict(reason="等待指标"),409)["error"]=="verified_recovery_deployment_required"
    notice=dict(reference="night-shift",phase="investigating",impact_type="errors",next_update="2027-03-02T03:00:00Z",
                audience="internal",internal_note="调试附件只允许成员读取",attachment_ref="internal-ticket-5")
    assert release.call(path+"/notices","POST",notice,201)["public_id"] is None
    public=dict(notice,reference="public-night",audience="public")
    link=release.call(path+"/notices","POST",public,201)["public_id"]
    assert release.call(path+"/notices","POST",public,201)["public_id"]==link
    with urlopen(origin+"/api/status/"+link) as response:
        latest=json.load(response)
    assert set(latest)=={"service","phase","impact_type","next_update"} and latest["phase"]=="investigating"
    assert "internal-ticket-5" not in json.dumps(latest)
    with urlopen(origin+"/status/"+link) as response:
        assert '服务状态公告' in response.read().decode()
    internal=release.call(path)["notices"]
    assert internal[0]["attachment_ref"]=="internal-ticket-5" and internal[1]["attachment_ref"] is None
    print("Incident intake: ten distinct production events, one independent staging incident, preserved originals, midnight and delegated handover, historical dependency snapshot and commander confirmation.",flush=True)


if __name__=="__main__":
    run(sys.argv[1])

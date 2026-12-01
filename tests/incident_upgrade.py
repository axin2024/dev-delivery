"""Seed an unsigned V4 service and resume its original approval after a V5 migration."""
import json
from pathlib import Path
import sys
from baselines_http import Session
from release_services_http import run


def seed(origin,path):
    tenant,password,_,_,engineer,release,base,services,pins,repos=run(origin)
    owner=engineer.call("/api/session")["actor"]["account_id"]
    service=release.call(base+"/release-services","POST",dict(code="handoff",name="Pending approval",owner_id=owner,repository_id=repos[0]),201)
    assert service["artifact_id"] is None
    path.write_text(json.dumps(dict(tenant=tenant,password=password,base=base,service=service["service_id"],pin=pins[0],owner=owner)),encoding="utf8")


def resume(origin,path):
    state=json.loads(path.read_text(encoding="utf8"))
    eng=Session(origin)
    eng.login(state["tenant"],"engineer@example.test",state["password"])
    scope=state["base"]+"/release-services/"+str(state["service"])
    prior=eng.call(scope)
    assert prior["revision"]==1 and prior["artifact_id"] is None and prior["owner_id"]==state["owner"]
    signed=eng.call(scope+"/pin","PUT",state["pin"])
    assert signed["revision"]==2 and signed["digest"]==state["pin"]["digest"] and signed["signed_by"]==state["owner"]
    assert eng.call(state["base"]+"/incidents")["items"]==[]
    print("V4 pending service",state["service"],"signed at revision",signed["revision"],"artifact",signed["artifact_id"],"digest",signed["digest"])


if __name__=="__main__":
    (seed if sys.argv[1]=="seed" else resume)(sys.argv[2],Path(sys.argv[3]))

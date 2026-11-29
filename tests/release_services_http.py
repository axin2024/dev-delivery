"""Exercise dependency ordering and owner-signed build provenance via real project HTTP endpoints."""
import hashlib
import json
import os
import re
import secrets
import sys
from pathlib import Path

from baselines_http import member, provision
from release_candidates_http import content


def run(origin):
    if not re.search(r"(?:^mysql:|;)dbname=delivery_test_[a-z0-9_]+(?:;|$)", os.environ.get("DELIVERY_DSN","")):
        raise RuntimeError("Use a disposable delivery_test_* database.")
    tenant = "trains-" + secrets.token_hex(5)
    secret = secrets.token_hex(20)
    admin = provision(origin,tenant,secret)
    product, product_id = member(admin,origin,tenant,secret,"product")
    _, signer_id = member(admin,origin,tenant,secret,"business")
    engineer, owner = member(admin,origin,tenant,secret,"engineer")
    release, manager = member(admin,origin,tenant,secret,"release_manager")
    project = product.call("/api/projects","POST",dict(code="dispatch",title="Dispatch",charter="Release distribution services",
                           product_owner_id=product_id,business_signer_id=signer_id),201)["id"]
    base = f"/api/projects/{project}"
    for account in (owner,manager):
        product.call(f"{base}/members/{account}","PUT",{"enabled":True})
    path = base + "/release-services"
    outsider = provision(origin,"elsewhere-"+secrets.token_hex(5),secret)
    outsider.call(path,status=404)
    ids, pins, repositories = [], [], []
    for name in ("billing","orders","schema"):
        repo=product.call(base+"/repositories","POST",dict(name=name,provider="manual",provider_repository_id=name),201)["id"]
        repositories.append(repo)
        service=release.call(path,"POST",dict(code=name,name=name,repository_id=repo,owner_id=owner),201)
        ids.append(service["service_id"])
        events=f"{base}/repositories/{repo}/events"
        def event(action,body):
            return product.call(events,"POST",dict(version=1,provider="manual",provider_repository_id=name,type=action,event_id=action,data=body))
        payload=json.dumps({"protocol":1,"name":name,"release":1,"add_fields":["billing_code"] if name=="schema" else [],
                            "requires":["billing_code"],"forbids":["old_index"] if name=="schema" else []}).encode()
        commit=hashlib.sha1(payload).hexdigest()
        snapshot=event("ref.updated",dict(branch="main",before_sha=None,before_snapshot_id=None,commit_sha=commit,forced=False,message=name))["snapshot"]
        build=event("build.updated",dict(snapshot_id=snapshot["id"],commit_sha=commit,run_id="run-1",run_sequence=1,status="passed"))
        digest=hashlib.sha256(payload).hexdigest()
        artifact=release.call(base+"/artifacts","POST",dict(build_id=build["build_id"],name=name+".bin",sha256=digest),201)
        pin={"revision":1,"artifact_id":artifact["id"],"digest":digest}
        pins.append(pin)
        sign=path+"/"+str(ids[-1])+"/pin"
        assert engineer.call(sign,"PUT",pin,409)["error"]=="service_artifact_mismatch"
        content(release,f"{base}/artifacts/{artifact['id']}/content",payload)
        assert release.call(sign,"PUT",pin,403)["error"]=="service_owner_required"
        signed=engineer.call(sign,"PUT",pin)
        assert signed["signed_by"]==owner and signed["commit_sha"]==commit and signed["digest"]==digest
    for consumer in ids[:2]:
        engineer.call(f"{path}/{consumer}/dependencies","PUT",dict(revision=2,upstream_ids=ids[2:]))
    graph=product.call(path)
    assert graph["order"]==[ids[2],ids[0],ids[1]] and graph["cycle"]==[]
    loop=engineer.call(f"{path}/{ids[2]}/dependencies","PUT",dict(revision=2,upstream_ids=ids[:1]),409)
    assert loop["details"]["cycle"]==[ids[0],ids[2],ids[0]]
    assert product.call(path)==graph
    assert engineer.call(f"{path}/{ids[0]}/pin","PUT",dict(pins[1],revision=3),409)["error"]=="service_artifact_mismatch"
    print("Release services passed: verified files in three repositories, owner signatures, schema before both consumers, cycle path and unchanged revisions.")
    return tenant,secret,admin,product,engineer,release,base,ids,pins,repositories


def browser_services(origin, tenant, secret, ids, pins, evidence):
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("DELIVERY_BROWSER_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 900})
            errors = []
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.goto(origin)
            form = page.locator("#login")
            for label, value in (("租户", tenant), ("邮箱", "engineer@example.test"), ("密码", secret)):
                form.get_by_label(label).fill(value)
            form.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="项目").get_by_role("button", name="dispatch", exact=False).press("Enter")
            page.get_by_role("button", name="打开发布看板").press("Enter")
            catalog = page.locator("#train-services")
            billing, orders, schema = [catalog.locator(f"#catalog-service-{service}") for service in ids]
            select = orders.get_by_role("button", name="orders", exact=True)
            select.press("Enter")
            expect(select).to_be_focused()
            expect(select).to_have_attribute("aria-pressed", "true")
            expect(schema).to_contain_text("直接前置")
            expect(billing).to_have_attribute("data-service-relation", "")
            expect(orders).to_contain_text(pins[1]["digest"])
            expect(schema).to_contain_text(pins[2]["digest"])
            editor = orders.locator("details").filter(has_text="编辑上游服务")
            editor.locator("summary").press("Enter")
            editor.get_by_label("选择完整上游集合").select_option(str(ids[0]))
            with page.expect_response(lambda response: response.url.endswith(f"/{ids[1]}/dependencies") and response.request.method == "PUT") as saved:
                editor.get_by_role("button", name="编辑上游服务").press("Enter")
            assert saved.value.ok and saved.value.json()["service_id"] == ids[1]
            expect(select).to_be_focused()
            expect(billing).to_contain_text("直接前置")
            expect(schema).to_contain_text("间接前置")
            selection = catalog.get_by_role("status").filter(has_text="前置服务")
            expect(selection).to_contain_text("负责人 #")
            expect(selection).to_contain_text("前置服务 2 个")
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            catalog.scroll_into_view_if_needed()
            page.screenshot(path=evidence / f"catalog-dependencies-{width}.png")
            editor.locator("summary").press("Enter")
            editor.get_by_label("选择完整上游集合").select_option(str(ids[2]))
            with page.expect_response(lambda response: response.url.endswith(f"/{ids[1]}/dependencies") and response.request.method == "PUT") as restored:
                editor.get_by_role("button", name="编辑上游服务").press("Enter")
            assert restored.value.ok and restored.value.json()["service_id"] == ids[1]
            expect(schema).to_contain_text("直接前置")
            assert errors == [], errors
            page.close()
        browser.close()
    print("Service dependency view passed: keyboard focus, direct and transitive predecessors, owner and verified digests at 1440px and 390px.")


if __name__=="__main__":
    origin = sys.argv[1]
    tenant, secret, _, _, _, _, _, ids, pins, _ = run(origin)
    if directory := os.getenv("DELIVERY_TEST_SERVICE_EVIDENCE"):
        browser_services(origin, tenant, secret, ids, pins, Path(directory))

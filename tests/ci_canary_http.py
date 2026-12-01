"""Exercise a healthy rollout and a recoverable canary failure over real HTTP."""
import hashlib
import json
import math
import os
from pathlib import Path
import subprocess
import sys
import time
from urllib.parse import urlparse

from baselines_http import Session, member
from canary_fixture import CanaryFixture
from git_delivery_http import signed
from release_candidates_http import content
from release_services_http import run as setup
from release_trains_http import instant


def run(origin, peer, fixture, evidence, incidents=False):
    tenant, password, admin, product, engineer, release, base, catalog_services, _, _ = setup(origin)
    tester, tester_id = member(admin, origin, tenant, password, "tester")
    reader = Session(peer)
    reader.login(tenant, "business@example.test", password)
    product.call(f"{base}/members/{tester_id}", "PUT", {"enabled": True})
    owner = engineer.call("/api/session")["actor"]["account_id"]
    scope = tester.call("/api/session")["actor"]["tenant_id"]
    repository = product.call(base+"/repositories", "POST",
        dict(name="Canary CI", provider="github", provider_repository_id="canary-node"), 201)["id"]
    repo = f"{base}/repositories/{repository}"
    key = product.call(repo+"/connector", "POST")

    def event(name, kind, data):
        return dict(version=1, provider="github", provider_repository_id="canary-node", type=kind, event_id=name, data=data)

    service = release.call(base+"/release-services", "POST",
        dict(code="canary", name="canary", owner_id=owner, repository_id=repository), 201)["service_id"]
    service_path = f"{base}/release-services/{service}"
    connection = dict(revision=0, ci_source="github-actions", deployment_key="canary-app", metric_key="canary-http",
                      required_checks=["test", "provenance"])
    assert release.call(service_path+"/connection", "PUT", connection, 403)["error"] == "service_owner_required"
    assert engineer.call(service_path+"/connection", "PUT", connection)["connection"]["revision"] == 1
    assert reader.call(service_path+"/connection")["deploy"] == "configured"
    package = b'{"protocol":1,"name":"canary","release":2,"add_fields":["new_label"]}'
    sha = hashlib.sha1(package).hexdigest()
    stable = hashlib.sha256(b"baseline A").hexdigest()
    digest = hashlib.sha256(package).hexdigest()
    ref = event("ref-b", "ref.updated",
                dict(branch="main", before_sha=None, before_snapshot_id=None, commit_sha=sha, forced=False, message="release B"))
    snap = signed(origin, key, ref)["snapshot"]["id"]

    def build(sequence, status):
        checks = [dict(name="test",status=status), dict(name="provenance",status="passed")]
        return event(f"build-{sequence}", "build.updated", dict(snapshot_id=snap, commit_sha=sha, run_id=f"run-{sequence}",
            run_sequence=sequence, status="passed", ci_evidence=dict(source="github-actions", checks=checks, artifact_digests=[digest])))

    good = build(2, "passed")
    assert product.call(repo+"/events", "POST", good, 403)["error"] == "signed_ci_evidence_required"
    assert signed(origin, key, good, 401, secret="0"*64)["error"] == "connector_signature_invalid"

    def artifact(payload):
        receipt = signed(origin, key, payload)
        assert receipt["ci_verified"] and signed(peer, key, payload) == receipt
        item = release.call(base+"/artifacts", "POST", dict(build_id=receipt["build_id"], name="canary.bin", sha256=digest), 201)
        content(release, f"{base}/artifacts/{item['id']}/content", package)
        return dict(revision=1, artifact_id=item["id"], digest=digest)

    rejected = engineer.call(service_path+"/pin", "PUT", artifact(build(1, "failed")), 409)
    assert rejected["error"] == "ci_artifact_unverified" and rejected["details"]["failed_checks"] == ["test"]
    pin = artifact(good)
    engineer.call(service_path+"/pin", "PUT", pin)
    req = product.call(base+"/requirements", "POST", dict(code="canary", title="Canary", summary="Verify CI rollout"), 201)
    product.call(f"{base}/requirements/{req['id']}/criteria", "POST",
                 dict(code="traffic", title="Traffic", statement="Verify traffic"), 201)
    baseline = product.call(base+"/baselines", "POST",
                            dict(title="Canary launch", scope_digest=product.call(base+"/scope")["scope_digest"]), 201)["id"]
    for command in ("backfill", "enable"):
        subprocess.run(["php", "bin/delivery.php", "train-pilot", tenant, command], check=True, capture_output=True)

    def environment(code, stage):
        env = release.call(base+"/environments", "POST", dict(code=code, name=code, stage=stage), 201)["id"]
        path = f"{base}/environments/{env}/train-access"
        product.call(path+"/owner", "PUT", dict(environment_rev=0, owner_id=tester_id))
        tester.call(path+"/connector", "PUT", dict(environment_rev=1, nodes=[dict(node="stage-1", region="lab")], enabled=True))
        return env

    staging = environment("stage", "staging")
    terms = dict(revision=1, previous_policy_revision=0, traffic_waves=[1000,10000], window_seconds=1,
                 max_delay_seconds=4, min_requests=100, max_error_bps=200, consecutive_windows=2, automatic_restore=True)

    def prepare(code):
        production = environment(code, "production")
        if incidents and code=="blocked-rollout":
            incident.hold_other_service(catalog_services[0],production)
        target = dict(scope=f"{scope}:{base.split('/')[-1]}:{production}", service=service, deployment_key=connection["deployment_key"])
        fixture.seed(target, stable)
        train = release.call(base+"/release-trains", "POST", dict(code=code, title=code, baseline_id=baseline, service_ids=[service],
                             staging_id=staging, production_id=production), 201)
        url = f"{base}/release-trains/{train['id']}"
        release.call(url+"/freeze", "POST", {"revision":0}, 201)
        assert tester.call(url+"/rehearse", "POST", dict(revision=1, service_id=service, node="stage-1"))["state"] == "passed"
        tester.call(url+"/approve", "POST", dict(revision=1, service_id=service, digest=digest,
                    staging_rev=2, production_rev=2, expires_at=instant(40)), 201)
        release.call(url+"/window", "POST", dict(revision=1, starts_at=instant(-1), ends_at=instant(20)), 201)
        path = url+"/canary"
        reader.call(path+"/preview", "POST", terms, 403)
        draft = release.call(path+"/preview", "POST", terms, 201)
        proof = draft["policy"]["components"][0]["build"]
        assert (proof["digest"], proof["commit_sha"], proof["provider_run_id"]) == (digest, sha, "run-2")
        old = dict(policy_revision=draft["policy_revision"], policy_digest=draft["policy_digest"])
        next_draft = release.call(path+"/preview", "POST", dict(terms, previous_policy_revision=1), 201)
        approved = dict(policy_revision=next_draft["policy_revision"], policy_digest=next_draft["policy_digest"])
        assert tester.call(path+"/approve", "POST", old, 409)["error"] == "canary_policy_changed"
        tester.call(path+"/approve", "POST", approved, 201)
        reader.call(path+"/advance", "POST", dict(approved, wave=1), 403)
        reader.call(path+"/refresh", "POST", approved, 403)
        release.call(path+"/advance", "POST", dict(approved,wave=1), 202)
        return path, approved, old, target, next_draft["id"]

    def worker(policy):
        return json.loads(subprocess.check_output(["php", "bin/delivery.php", "train-canary-step", str(policy)], timeout=18))

    def windows(target, plan, combinations, *, start=None, wrong=False):
        actual = fixture.actual(target)
        source = {name:actual[name] for name in ("deployment_id","candidate_digest","baseline_digest","traffic_bps")}
        source.update(target, wave=plan["current_wave"], metric_key=connection["metric_key"])
        if wrong:
            source["scope"] = "9:9:9"
        first = math.ceil(float(plan["opened_epoch"])) if start is None else start
        results = [dict(source,start=first+i,end=first+i+1,candidate=dict(requests=requests,errors=errors),
                        baseline=dict(requests=900 if actual["traffic_bps"] < 10000 else 0,errors=0))
                   for i,(requests,errors) in enumerate(combinations)]
        time.sleep(max(0, results[-1]["end"] + .05 - time.time()))
        fixture.windows[fixture.key(target)] = results
        return results

    healthy, approval, _, target, policy = prepare("healthy-rollout")
    deployed = worker(policy)
    assert deployed["opened_at"] and fixture.actual(target)["traffic_bps"] == 1000
    if incidents:
        from incident_release import ProductionIncident
        incident = ProductionIncident(origin, peer, base, service, target, engineer, release, reader, owner)
        incident.open(fixture.actual(target))
    healthy_windows = windows(target, deployed, [(100, 1), (125, 2)])
    fixture.windows[fixture.key(target)].append(healthy_windows[1])
    assert tester.call(healthy+"/refresh", "POST", approval)["plan"]["gate"] == "allowed"
    assert len(reader.call(healthy)["windows"]) == 2
    if incidents:
        assert release.call(healthy+"/advance","POST",dict(approval,wave=2),409)["error"]=="incident_service_frozen"
        incident.approve(pin,sha)
    queued = release.call(healthy+"/advance", "POST", dict(approval,wave=2), 202)
    assert queued["current_wave"] == 2
    deployed = worker(policy)
    assert fixture.actual(target)["traffic_bps"] == 10000
    if incidents:
        windows(target,deployed,[(130,2)])
        assert worker(policy)["gate"]!="allowed"
        assert release.call(incident.path+"/restore","POST",{"reason":"检查健康窗口"},409)["error"]=="two_healthy_windows_required"
    windows(target, deployed, [(130, 2), (101, 2)])
    assert worker(policy)["state"] == "completed"
    if incidents:
        incident.close(fixture.actual(target),signed(origin,key,good)["build_id"],evidence)
    healthy_evidence = reader.call(healthy)
    assert {window["wave"] for window in healthy_evidence["windows"]} == {1,2}

    bad, approval, old, target, policy = prepare("blocked-rollout")
    deployed = worker(policy)
    assert fixture.actual(target)["traffic_bps"] == 1000 and fixture.actual(target)["candidate_digest"] == digest
    windows(target, deployed, [(20,0), (25,0)], wrong=True)
    assert worker(policy)["reason"] == "metric_identity_mismatch"
    low = windows(target, deployed, [(20,0), (25,0)])
    assert worker(policy)["reason"] == "candidate_sample_too_low"
    time.sleep(max(0,low[-1]["end"]+terms["max_delay_seconds"]+1.05-time.time()))
    late = worker(policy)
    assert late["reason"] == "metrics_arrived_late", late
    assert release.call(bad+"/advance", "POST", dict(approval,wave=2), 409)["error"] == "canary_gate_closed"
    assert len(fixture.operations(target)) == 1
    windows(target, deployed, [(100,3), (120,5)], start=math.ceil(time.time()))
    interrupted = worker(policy)
    assert interrupted["state"] == "recovering" and interrupted["reason"] == "error_threshold_exceeded"
    fixture.drop_restore.add(fixture.key(target))
    assert worker(policy)["state"] == "recovering"
    actual = fixture.actual(target)
    assert (actual["traffic_bps"], actual["baseline_digest"], actual["baseline_replicas"]) == (0, stable, 10)
    assert reader.call(bad)["actions"][-1]["state"] == "unknown"
    assert tester.call(bad+"/approve", "POST", old, 409)["error"] == "canary_policy_changed"
    assert worker(policy)["state"] == "recovered"
    recovered = reader.call(bad)
    restored = recovered["actions"][-1]
    assert restored["receipt"]["observed"]["baseline_digest"] == stable and restored["state"] == "verified"
    assert fixture.operations(target)[-1] == (restored["operation_key"], "canary-restore")
    assert len(fixture.operations(target)) == 2
    assert [found for _,key,found in fixture.lookups if key == restored["operation_key"]] == [False,True]
    if incidents:
        assert reader.call(incident.other_path)["recovered_at"] is None
        assert restored["receipt"]["observed"]["baseline_digest"]==stable
        current_revision=engineer.call(service_path)["revision"]
        engineer.call(service_path+"/dependencies","PUT",dict(revision=current_revision,upstream_ids=[catalog_services[2]]))
        incident.verify_shared_dependency(catalog_services[0],catalog_services[2],healthy_evidence["actions"][-1]["receipt"]["observed"])
        incident.browser(origin,tenant,password,evidence)
    evidence.joinpath("canary-receipts.json").write_text(json.dumps(dict(healthy=healthy_evidence,recovered=recovered),indent=2),encoding="utf-8")
    browser(origin, tenant, password, evidence, healthy, bad)
    print("DEV-01 to DEV-06: verified signed CI, a healthy 10% to 100% rollout, stale and wrong-scope metrics, and one committed restoration across a lost response.")


def browser(origin, tenant, password, evidence, healthy, bad):
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("DELIVERY_BROWSER_CHANNEL","chrome"))
        for width, role, name, path, state, traffic in (
            (1366,"release_manager","healthy-rollout",healthy,"已通过","B 100% / A 0%"),
            (390,"business","blocked-rollout",bad,"已核实恢复","B 0% / A 100%"),
        ):
            page = browser.new_page(viewport=dict(width=width,height=900))
            errors = []
            page.on("pageerror",lambda error:errors.append(str(error)))
            page.goto(origin)
            form = page.locator("#login")
            for label,value in (("租户",tenant),("邮箱",role+"@example.test"),("密码",password)):
                form.get_by_label(label).fill(value)
            form.get_by_role("button",name="登录").press("Enter")
            page.get_by_role("navigation",name="项目").get_by_role("button",name="dispatch",exact=False).press("Enter")
            page.get_by_role("button",name="打开发布看板").press("Enter")
            with page.expect_response(lambda response:response.url.endswith(path)) as loaded:
                page.locator("#train-list").get_by_role("button",name=name,exact=False).press("Enter")
            assert loaded.value.ok
            panel = page.locator(".train-canary-board")
            expect(panel).to_contain_text(state)
            expect(panel).to_contain_text(traffic)
            expect(panel).to_contain_text("run-2")
            panel.locator("summary").filter(has_text="有效指标窗口").click()
            expect(panel).to_contain_text("B 10%")
            if role=="business":
                expect(panel.get_by_role("button",name="推进灰度波次",exact=False)).to_have_count(0)
            panel.scroll_into_view_if_needed()
            page.screenshot(path=evidence/f"canary-{width}.png")
            assert not errors, errors
            page.close()
        browser.close()


if __name__ == "__main__":
    output = Path(os.environ["DELIVERY_CANARY_EVIDENCE"])
    fixture = CanaryFixture(output/"canary-node.sqlite3", os.environ["DELIVERY_LEGACY_ADAPTER_URL"],
        os.environ["DELIVERY_TRAIN_ADAPTER_TOKEN"], os.environ["DELIVERY_TRAIN_METRICS_TOKEN"],
        urlparse(os.environ["DELIVERY_TRAIN_ADAPTER_URL"]).port)
    try:
        run(sys.argv[1], sys.argv[2], fixture, output, "--incidents" in sys.argv[3:])
    finally:
        fixture.close()

"""Freeze a cross-repository release, rehearse it on a separate node and race real production reservations."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
import hashlib
import json
import os
from pathlib import Path
import sqlite3
import subprocess
import sys
import time
from threading import Barrier

from baselines_http import Session, member
from release_candidates_http import content
from release_services_http import run as setup


def instant(minutes):
    return (datetime.now(timezone.utc)+timedelta(minutes=minutes)).strftime("%Y-%m-%dT%H:%M:%SZ")


def run(origin, peer):
    tenant,secret,admin,product,engineer,release,base,ids,pins,repos=setup(origin)
    tester,tester_id=member(admin,origin,tenant,secret,"tester")
    product.call(f"{base}/members/{tester_id}","PUT",{"enabled":True})
    project=int(base.split("/")[-1])
    req=product.call(base+"/requirements","POST",dict(code="invoice",title="Invoice field",summary="New invoice field"),201)
    product.call(f"{base}/requirements/{req['id']}/criteria","POST",dict(code="field",title="Invoice import",statement="Can read a new invoice field"),201)
    baseline=product.call(base+"/baselines","POST",dict(title="Invoice launch",scope_digest=product.call(base+"/scope")["scope_digest"]),201)
    stages={}
    for stage,nodes in [("staging",[{"node":"stage-1","region":"cn"}]),("production",[{"node":f"prod-{i:02}","region":"cn" if i<5 else "eu"} for i in range(10)])]:
        env=release.call(base+"/environments","POST",dict(code=stage,name=stage,stage=stage),201)["id"]
        stages[stage]=env
        access=f"{base}/environments/{env}/train-access"
        assert not tester.call(access)["enabled"]
        grant=product.call(access+"/owner","PUT",dict(environment_rev=0,owner_id=tester_id))
        assert not grant["enabled"]
        policy=dict(environment_rev=1,nodes=nodes,enabled=True)
        assert release.call(access+"/connector","PUT",policy,403)["error"]=="environment_owner_required"
        assert tester.call(access+"/connector","PUT",policy)["environment_rev"]==2
    path=base+"/release-trains"
    create=dict(code="nov-release",title="nov-release",baseline_id=baseline["id"],service_ids=ids,staging_id=stages["staging"],production_id=stages["production"])
    assert release.call(path,"POST",create,409)["error"]=="train_pilot_not_accepting"
    def pilot(cmd):
        return json.loads(subprocess.check_output(["php","bin/delivery.php","train-pilot",tenant,cmd],timeout=10))
    assert pilot("preflight")["conflict_ids"]==[]
    migrated=pilot("backfill")
    assert migrated["complete"] and migrated["through"]==baseline["id"] and pilot("backfill")==migrated
    assert pilot("enable")["state"]=="enabled"
    paths=[]
    for code in ("nov-release","reserve"):
        t=release.call(path,"POST",dict(code=code,title=code,baseline_id=baseline["id"],service_ids=ids,staging_id=stages["staging"],production_id=stages["production"]),201)
        train=path+"/"+str(t["id"])
        frozen=release.call(train+"/freeze","POST",{"revision":0},201)
        raw=content(engineer,train+"/manifests/1",filename=f"release-train-{t['id']}-r1.json")
        assert hashlib.sha256(raw).hexdigest()==frozen["manifest_digest"]
        manifest=json.loads(raw)
        assert manifest["baseline"]["manifest_digest"]==baseline["manifest_digest"]
        assert [p["service_id"] for p in manifest["components"]]==[ids[2],*ids[:2]]
        assert len({p["repository_id"] for p in manifest["components"]})==len({p["commit_sha"] for p in manifest["components"]})==3
        paths.append((train,manifest,raw))
    window={"revision":1,"starts_at":instant(-1)[:16]+":00Z","ends_at":instant(30)[:16]+":00Z"}
    expiry=instant(90)
    for train,manifest,_ in paths:
        assert release.call(train+"/window","POST",window,409)["error"]=="production_approval_required"
        early={"service_id":ids[0],"revision":1,"node":"stage-1"}
        assert tester.call(train+"/rehearse","POST",early,409)["error"]=="upstream_rehearsal_required"
        for pin in manifest["components"]:
            service=pin["service_id"]
            sign=dict(service_id=service,digest=pin["digest"],staging_rev=2,production_rev=2,revision=1,expires_at=expiry)
            assert tester.call(train+"/approve","POST",sign,409)["error"]=="rehearsal_required"
            poll=dict(service_id=service,revision=1,node="stage-1")
            receipt=tester.call(train+"/rehearse","POST",poll)
            assert receipt["state"]=="passed" and receipt["receipt"]["digest"]==pin["digest"] and receipt["receipt"]["probe"]["passed"]
            assert tester.call(train+"/rehearse","POST",poll)==receipt
            if service==ids[2] and train==paths[0][0]:
                assert receipt["receipt"]["migration"]["added"]==["billing_code"]
            assert release.call(train+"/approve","POST",sign,403)["error"]=="independent_environment_owner_required"
            tester.call(train+"/approve","POST",sign,201)
        assert tester.call(train+"/gates")["ready"]
    second=Session(peer)
    second.login(tenant,"release_manager@example.test",secret)
    barrier=Barrier(2)
    def reserve(args):
        actor,(train,_,_)=args
        barrier.wait(timeout=10)
        return actor.call(train+"/window","POST",window,(201,409))
    with ThreadPoolExecutor(2) as workers:
        results=list(workers.map(reserve,zip([release,second],paths)))
    assert sum("window_id" in r for r in results)==1
    winner=0 if "window_id" in results[0] else 1
    collision = results[1-winner]["details"]
    assert collision["window_id"] == results[winner]["window_id"] and collision["environment_id"] == stages["production"]
    assert collision["starts_at"][:19].replace(" ", "T") + "Z" == window["starts_at"]
    assert collision["ends_at"][:19].replace(" ", "T") + "Z" == window["ends_at"]
    train,manifest,old=paths[winner]
    assert release.call(train+"/window","POST",window,201)==results[winner]
    loser=paths[1-winner][0]
    calendar = base + "/release-train-calendar"
    if os.getenv("DELIVERY_VERIFY_BROWSER"):
        verify_train_calendar(release, tenant, secret, train, loser, window, collision)
    adjacent = release.call(loser+"/window","POST",dict(window,starts_at=window["ends_at"],ends_at=instant(45)),201)
    assert adjacent["state"] == "scheduled"
    assert collision["window_id"] in {row["window_id"] for row in release.call(calendar + "?month=" + window["starts_at"][:7])["items"]}
    assert adjacent["window_id"] in {row["window_id"] for row in release.call(calendar + "?month=" + window["ends_at"][:7])["items"]}
    assert release.call(calendar + "?month=2026-13",status=422)["details"]["field"] == "month"

    # Put an independent schema release across a future UTC month boundary.
    current_time = datetime.now(timezone.utc)
    edge = (current_time.replace(day=1, hour=0, minute=0, second=0, microsecond=0) + timedelta(days=64)).replace(day=1)
    edge_start, edge_end = edge - timedelta(minutes=15), edge + timedelta(minutes=15)
    utc = lambda date: date.strftime("%Y-%m-%dT%H:%M:%SZ")
    across = release.call(path, "POST", dict(create, code="calendar-edge", title="Calendar edge", service_ids=[ids[2]]), 201)
    across_url = path + "/" + str(across["id"])
    release.call(across_url + "/freeze", "POST", {"revision": 0}, 201)
    tester.call(across_url + "/rehearse", "POST", {"revision": 1, "service_id": ids[2], "node": "stage-1"})
    tester.call(across_url + "/approve", "POST", dict(service_id=ids[2], digest=manifest["components"][0]["digest"],
        staging_rev=2, production_rev=2, revision=1, expires_at=utc(edge_end + timedelta(minutes=15))), 201)
    across_booked = release.call(across_url + "/window", "POST", {"revision": 1, "starts_at": utc(edge_start), "ends_at": utc(edge_end)}, 201)
    for month in (utc(edge_start)[:7], utc(edge_end)[:7]):
        booked = next(row for row in release.call(calendar + "?month=" + month)["items"] if row["window_id"] == across_booked["window_id"])
        assert booked["train_rev"] == 1 and booked["environment_id"] == stages["production"]

    def replace_bundle(number,requires):
        previous=product.call(f"{base}/repositories/{repos[0]}")["items"][0]
        blob=json.dumps({"protocol":1,"name":"billing","release":number,"requires":requires}).encode()
        commit=hashlib.sha1(blob).hexdigest()
        digest=hashlib.sha256(blob).hexdigest()
        def event(action,data):
            return product.call(f"{base}/repositories/{repos[0]}/events","POST",dict(version=1,provider="manual",provider_repository_id="billing",
                                type=action,event_id=f"{action}-{number}",data=data))
        snapshot=event("ref.updated",dict(branch="main",before_sha=previous["commit_sha"],before_snapshot_id=previous["id"],
                       commit_sha=commit,forced=False,message="New billing release"))["snapshot"]
        build=event("build.updated",dict(snapshot_id=snapshot["id"],commit_sha=commit,run_id=f"run-{number}",run_sequence=1,status="passed"))
        artifact=release.call(base+"/artifacts","POST",dict(build_id=build["build_id"],name="billing.bin",sha256=digest),201)
        content(release,f"{base}/artifacts/{artifact['id']}/content",blob)
        service=engineer.call(f"{base}/release-services/{ids[0]}")
        engineer.call(f"{base}/release-services/{ids[0]}/pin","PUT",dict(revision=service["revision"],digest=digest,artifact_id=artifact["id"]))
        return release.call(train+"/replace","POST",dict(revision=number-1,service_id=ids[0],digest=digest,reason="Billing compatibility correction"),201)
    replacement=replace_bundle(2,["unknown_field"])
    assert replacement["train_rev"]==2
    assert collision["window_id"] not in {row["window_id"] for row in release.call(calendar + "?month=" + window["starts_at"][:7])["items"]}
    gates=engineer.call(train+"/gates")
    assert [c["service_id"] for c in gates["components"] if c["approval"] is None]==[ids[0]]
    assert content(engineer,train+"/manifests/1",filename=f"release-train-{manifest['train_id']}-r1.json")==old
    for service in [ids[2],ids[0]]:
        r=tester.call(train+"/rehearse","POST",dict(revision=2,service_id=service,node="stage-1"))
    assert r["state"]=="failed" and r["receipt"]["probe"]["missing"]==["unknown_field"]
    assert release.call(train+"/window","POST",dict(window,revision=2),409)["error"]=="production_approval_required"
    print("A3-A6 passed: immutable three-repository download, one winner across two HTTP servers, adjacent window, actual migration and failed health probe, scoped approval invalidation.")
    if os.getenv("DELIVERY_VERIFY_BROWSER"):
        verify_two_service_blocker(release,tester,path,baseline["id"],stages,ids[2],ids[0],tenant,secret)
    rollout(release,tester,path,baseline["id"],stages,ids[2],manifest["components"][0]["digest"],tenant,secret)
    from train_recovery_http import verify
    for incompatible in (False,True):
        verify(product,release,tester,tester_id,base,stages["staging"],baseline["id"],ids[2],manifest["components"][0]["digest"],
               incompatible, browser_access=(tenant, secret) if os.getenv("DELIVERY_VERIFY_BROWSER") and not incompatible else None)
    if os.getenv("DELIVERY_VERIFY_TRAIN_CAPACITY"):
        from train_capacity_http import measure
        measure(product,engineer,release,tester,tester_id,base,baseline["id"],stages)
    assert pilot("drain")["state"]=="draining"
    assert release.call(path,"POST",dict(create,code="post-drain"),409)["error"]=="train_pilot_not_accepting"
    assert isinstance(pilot("pending")["items"],list)


def verify_train_calendar(release, tenant, secret, booked, conflicting, window, collision):
    from playwright.sync_api import expect, sync_playwright

    evidence = Path(os.environ["DELIVERY_TRAIN_ADAPTER_DATA"]).parent
    booked_title = release.call(booked)["title"]
    conflicting_title = release.call(conflicting)["title"]
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("DELIVERY_BROWSER_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 900})
            page.goto(release.origin)
            form = page.locator("#login")
            for label, value in (("租户", tenant), ("邮箱", "release_manager@example.test"), ("密码", secret)):
                form.get_by_label(label).fill(value)
            form.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="项目").get_by_role("button", name="dispatch", exact=False).press("Enter")
            page.get_by_role("button", name="打开发布看板").press("Enter")
            calendar = page.locator("#train-calendar")
            calendar.locator("summary").press("Enter")
            month = calendar.get_by_label("日历月份（UTC）")
            month.fill(window["starts_at"][:7])
            search = calendar.get_by_role("button", name="查看月份", exact=True)
            with page.expect_response(lambda response: "/release-train-calendar?" in response.url):
                search.press("Enter")
            expect(search).to_be_enabled()
            booked_row = calendar.locator(f"[data-window-id='{collision['window_id']}']")
            expect(booked_row).to_contain_text(booked_title)
            expect(booked_row).to_contain_text(collision["environment_name"])
            expect(booked_row).to_contain_text("清单修订 1")
            expect(booked_row).to_be_visible()
            page.screenshot(path=evidence / f"window-calendar-{width}.png")
            booked_row.press("Enter")
            detail = page.locator("#train-detail")
            expect(detail.get_by_role("heading", name=booked_title, exact=False)).to_be_focused()
            expect(detail).to_contain_text(f"生产窗口 #{collision['window_id']}")
            page.locator("#train-list").get_by_role("button", name=conflicting_title, exact=False).press("Enter")
            editor = detail.locator("details").filter(has_text="预约生产窗口")
            editor.locator("summary").press("Enter")
            expect(page.locator("main")).to_have_attribute("aria-busy", "false")
            for key, label in (("starts_at", "开始（UTC）"), ("ends_at", "结束（UTC）")):
                editor.get_by_label(label).fill(window[key][:16])
            with page.expect_response(lambda response: response.url.endswith(conflicting + "/window") and response.request.method == "POST") as failed:
                editor.get_by_role("button", name="预约生产窗口", exact=True).press("Enter")
            assert failed.value.status == 409 and failed.value.json()["details"] == collision
            alert = editor.get_by_role("alert")
            for expected in (collision["environment_name"], collision["starts_at"][:19], collision["ends_at"][:19], f"窗口 #{collision['window_id']}"):
                expect(alert).to_contain_text(expected)
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            alert.scroll_into_view_if_needed()
            page.screenshot(path=evidence / f"window-conflict-{width}.png")
            page.close()
        browser.close()
    print("Train calendar passed: keyboard opens the exact reservation, overlapping form shows UTC range and environment on desktop and mobile.")


def verify_two_service_blocker(release, tester, path, baseline, stages, upstream, downstream, tenant, secret):
    from playwright.sync_api import sync_playwright, expect

    title = "Two-service evidence"
    created = release.call(path, "POST", dict(code="two-service", title=title, baseline_id=baseline,
        service_ids=[downstream, upstream], staging_id=stages["staging"], production_id=stages["production"]), 201)
    train = f"{path}/{created['id']}"
    release.call(train + "/freeze", "POST", {"revision": 0}, 201)
    rehearse = train + "/rehearse"
    poll = dict(revision=1, node="stage-1", service_id=downstream)
    assert tester.call(rehearse, "POST", poll, 409)["error"] == "upstream_rehearsal_required"
    evidence = Path(os.environ["DELIVERY_TRAIN_ADAPTER_DATA"]).parent

    def open_train(browser, width, who):
        page = browser.new_page(viewport={"width": width, "height": 900})
        page.goto(release.origin)
        form = page.locator("#login")
        for label, value in (("租户", tenant), ("邮箱", f"{who}@example.test"), ("密码", secret)):
            form.get_by_label(label).fill(value)
        form.get_by_role("button", name="登录").press("Enter")
        page.get_by_role("navigation", name="项目").get_by_role("button", name="dispatch", exact=False).press("Enter")
        page.get_by_role("button", name="打开发布看板").press("Enter")
        page.get_by_role("button", name=title, exact=False).press("Enter")
        return page

    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("DELIVERY_BROWSER_CHANNEL", "chrome"))
        owner = open_train(browser, 1440, "tester")
        upstream_card = owner.locator(f"#train-service-{upstream}")
        required = upstream_card.get_by_role("region", name="必签预演证据")
        signoff = upstream_card.get_by_role("region", name="生产环境签核")
        expect(required).to_contain_text("cn/stage-1 · 待预演")
        expect(signoff).to_contain_text("缺少通过的必签预演")
        with owner.expect_response(lambda response: response.url.endswith(train + "/rehearse") and response.request.method == "POST") as submitted:
            required.get_by_role("button", name="预演 schema / stage-1").press("Enter")
        assert submitted.value.ok
        passed = submitted.value.json()
        assert passed["state"] == "passed"
        expect(required).to_contain_text(f"预演 #{passed['rehearsal_id']} · 清单修订 1 · 环境修订 2")
        signoff.get_by_text("签核 schema", exact=True).first.press("Enter")
        signoff.get_by_label("签核有效至（UTC）").fill(instant(45)[:16])
        with owner.expect_response(lambda response: response.url.endswith(train + "/approve") and response.request.method == "POST") as submitted:
            signoff.get_by_role("button", name="签核 schema", exact=True).press("Enter")
        assert submitted.value.status == 201
        approval = submitted.value.json()
        expect(signoff).to_contain_text(f"签核 #{approval['approval_id']}")
        owner.close()

        blocked = tester.call(rehearse, "POST", poll)
        assert blocked["state"] == "failed" and blocked["receipt"]["probe"]["missing"] == ["unknown_field"]
        gates = release.call(train + "/gates")
        assert [row["service_id"] for row in gates["components"]] == [upstream, downstream]
        assert [row["ready"] for row in gates["components"]] == [True, False]
        first, second = gates["components"]
        signed = first["approval"]
        assert signed["id"] == approval["approval_id"] and signed["digest"] == passed["receipt"]["digest"]
        assert (signed["signed_revision"], signed["staging_rev"], signed["production_rev"]) == (1, 2, 2)
        assert second["targets"][0]["receipt"]["digest"] == blocked["receipt"]["digest"]
        for width in (1440, 390):
            page = open_train(browser, width, "release_manager")
            readiness = page.locator(".train-readiness")
            cards = readiness.locator("article")
            expect(cards).to_have_count(2)
            expect(cards.nth(0)).to_contain_text("schema")
            expect(cards.nth(1)).to_contain_text("billing")
            snapshot = cards.nth(0).get_by_role("region", name="生产环境签核")
            expect(snapshot).to_contain_text(f"签核 #{signed['id']} · 签核人 #{signed['approved_by']}")
            expect(snapshot).to_contain_text("预演环境修订 2 · 生产环境修订 2")
            blocker = readiness.get_by_role("link", name="billing · 预演失败")
            blocker.press("Enter")
            expect(cards.nth(1)).to_be_focused()
            expect(cards.nth(1)).to_contain_text(blocked["receipt"]["digest"])
            failed = cards.nth(1).get_by_role("region", name="必签预演证据")
            expect(failed).to_contain_text(f"预演 #{blocked['rehearsal_id']} · 清单修订 1 · 环境修订 2")
            expect(failed.get_by_text("unknown_field", exact=False)).to_be_visible()
            expect(cards.nth(1).get_by_role("region", name="生产环境签核")).to_contain_text("缺少通过的必签预演")
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            readiness.screenshot(path=evidence / f"two-service-blocker-{width}.png")
            page.close()
        browser.close()
    (evidence / "two-service-blocker.json").write_text(json.dumps(dict(gates=gates, blocking_receipt=blocked), indent=2), encoding="utf-8")
    print("v3 two-service train: schema first, billing first blocker, exact failed probe and digest reached by keyboard at both widths.")


def rollout(release,tester,path,baseline,stages,service,digest,tenant,secret):
    create=dict(code="canary",title="Schema rollout",baseline_id=baseline,service_ids=[service],
                staging_id=stages["staging"],production_id=stages["production"])
    train=path+"/"+str(release.call(path,"POST",create,201)["id"])
    release.call(train+"/freeze","POST",dict(revision=0),201)
    assert tester.call(train+"/rehearse","POST",dict(revision=1,service_id=service,node="stage-1"))["state"]=="passed"
    tester.call(train+"/approve","POST",dict(service_id=service,digest=digest,revision=1,staging_rev=2,production_rev=2,expires_at=instant(60)),201)
    approval=release.call(train+"/window","POST",dict(revision=1,starts_at=instant(-1),ends_at=instant(15)),201)["approval_id"]
    spec=dict(revision=1,min_requests=100,max_error_bps=200,interval_seconds=300,
              waves=[dict(percent=p,regions=["cn","eu"]) for p in (10,40,50)])
    board=release.call(train+"/wave-plan","POST",spec,201)
    assert [len(w["targets"]) for w in board["waves"]]==[1,4,5]
    assert len({n for w in board["waves"] for n in w["targets"]})==10
    assert board==release.call(train+"/wave-plan","POST",spec,201)
    evidence=[]
    for i,wave in enumerate(board["waves"]):
        path_wave=f"{train}/waves/{wave['wave_id']}"
        empty=tester.call(path_wave+"/observations","POST",{},201)
        assert empty["decision"]=="await_samples"
        empty_summary=release.call(train+"/wave-plan")["waves"][i]["observation"]
        assert empty_summary["observation_id"]==empty["observation_id"]
        assert (empty_summary["before_sample_count"],empty_summary["after_sample_count"],empty_summary["last_measured_at"])==(0,0,None)
        request=dict(revision=1,approval_id=approval,observation_id=empty["observation_id"])
        key=f"promote-{i}"
        assert release.call(path_wave+"/advance","POST",request,409,key=key)["error"]=="quality_gate_closed"
        anchor=datetime.fromisoformat(empty["anchor_at"]).replace(tzinfo=timezone.utc,microsecond=0)
        for offset,errors in ((-1,0),(1,30 if i==1 else 0)):
            measured=anchor+timedelta(seconds=offset)
            time.sleep(max(0,measured.timestamp()-time.time()+0.05))
            sample=dict(sample_key=f"quality-{offset}",measured_at=measured.strftime("%Y-%m-%dT%H:%M:%SZ"),requests=1000,errors=errors)
            saved=tester.call(path_wave+"/samples","POST",sample,201)
            assert tester.call(path_wave+"/samples","POST",sample,201)==saved
            assert tester.call(path_wave+"/samples","POST",dict(sample,requests=1001),409)["error"]=="sample_key_conflict"
        assert release.call(train+"/wave-plan")["waves"][i]["observation"]==empty_summary
        obs=tester.call(path_wave+"/observations","POST",{},201)
        observed=release.call(train+"/wave-plan")["waves"][i]["observation"]
        assert (observed["before_sample_count"],observed["after_sample_count"])==(1,1)
        assert datetime.fromisoformat(observed["last_measured_at"]).replace(tzinfo=timezone.utc)==measured
        request["observation_id"]=obs["observation_id"]
        if i==1:
            assert obs["decision"]=="pause" and obs["after_errors"]==30 and obs["after_requests"]==1000
            assert release.call(path_wave+"/advance","POST",request,409,key=key)["error"]=="quality_gate_closed"
            waiver=dict(observation_id=obs["observation_id"],reason="Operator reviewed incident and authorized bounded exposure",expires_at=instant(5))
            release.call(path_wave+"/waivers","POST",waiver,403)
            tester.call(path_wave+"/waivers","POST",waiver,201)
        else:
            assert obs["decision"]=="allow"
        accepted=release.call(path_wave+"/advance","POST",request,202,key=key)
        assert accepted==release.call(path_wave+"/advance","POST",request,202,key=key)
        assert release.call(path_wave+"/advance","POST",request,409,key=key+"-other")["error"]=="wave_already_accepted"
        xid=accepted["execution_id"]
        def step():
            cmd=subprocess.run(["php","bin/delivery.php","train-step",str(xid)],capture_output=True,text=True,timeout=25)
            assert cmd.returncode==0,(cmd.stdout,cmd.stderr)
            return json.loads(cmd.stdout)
        detail=f"{train}/executions/{xid}"
        if i==0:
            assert step()["state"]=="unknown"
            uncertain=release.call(detail)
            assert uncertain["targets"][0]["state"]=="unknown"
            progress=release.call(train+"/wave-plan")["waves"][0]["progress"]
            assert (progress["completed"],progress["total"],progress["unknown"])==(0,1,1)
            assert progress["first_pending"]["node"]==uncertain["targets"][0]["node"]
            if os.getenv("DELIVERY_VERIFY_BROWSER"):
                browser_trace(release.origin,tenant,secret,uncertain,"unknown")
        if i==1:
            tester.call(train+"/pause","POST",dict(reason="Check second wave"))
            assert step()["state"]=="paused"
            tester.call(train+"/resume","POST",dict(reason="Continue pinned targets"))
        if i==2:
            worker=subprocess.Popen(["php","bin/delivery.php","train-worker"],stdout=subprocess.DEVNULL)
            try:
                until=time.monotonic()+35
                while time.monotonic()<until and release.call(detail)["wave_state"]!="done":
                    assert worker.poll() is None
                    time.sleep(0.25)
                assert release.call(detail)["wave_state"]=="done"
            finally:
                worker.terminate()
                worker.wait(timeout=5)
        else:
            for _ in wave["targets"]:
                result=step()
            assert result["state"]=="done",result
        done=release.call(detail)
        assert [r["node"] for r in done["targets"]]==accepted["pinned_targets"]
        assert all(r["state"]=="done" and r["receipt"]["observed_digest"]==digest for r in done["targets"])
        if i==0:
            assert [e["command"] for e in done["timeline"]]==["result","current","apply","result","current"]
            op=done["targets"][0]["operation_key"]
            stores=Path(os.environ["DELIVERY_TRAIN_ADAPTER_DATA"])
            rows=[]
            for dbfile in stores.glob("*.sqlite"):
                with sqlite3.connect(dbfile.as_uri()+"?mode=ro",uri=True) as db:
                    if db.execute("SELECT 1 FROM operations WHERE op=?",(op,)).fetchone():
                        rows.extend(db.execute("SELECT op,digest,kind FROM operations").fetchall())
            assert rows==[(op,digest,"apply")],rows
            evidence.append(dict(method="POST",path=path_wave+"/advance",idempotency_key=key,request=request,
                                 accepted=accepted,unknown=uncertain,done=done,node_operations=rows))
            if os.getenv("DELIVERY_VERIFY_BROWSER"):
                browser_trace(release.origin,tenant,secret,done,"done")
            record=dict(operation=op,node=done["targets"][0]["node"],digest=digest,external_receipt="shift-log/canary-first")
            release.call(detail+"/handover","POST",record,403)
            receipt=tester.call(detail+"/handover","POST",record)
            assert receipt["verified"]["digest"]==digest and tester.call(detail+"/handover","POST",record)==receipt
            assert tester.call(detail+"/handover","POST",dict(record,external_receipt="changed"),409)["error"]=="manual_receipt_conflict"
    final=release.call(train+"/wave-plan")
    assert final["state"]=="completed" and all(w["state"]=="done" for w in final["waves"])
    assert all(w["progress"]["completed"]==len(w["targets"]) and w["progress"]["first_pending"] is None for w in final["waves"])
    (stores.parent/"wave-evidence.json").write_text(json.dumps(dict(waves=final,evidence=evidence),indent=2),encoding="utf-8")
    print("A7-A10 passed: ten unique nodes in waves of one, four and five; empty sample gate, 3% error pause, approved waiver, paused worker and single node effect after lost response.")


def browser_trace(origin,tenant,secret,execution,state):
    from playwright.sync_api import sync_playwright, expect
    with sync_playwright() as pw:
        browser=pw.chromium.launch(channel=os.environ.get("DELIVERY_BROWSER_CHANNEL","chrome"),headless=True)
        page=browser.new_page(viewport={"width":1440,"height":950})
        page.set_default_timeout(10000)
        page.goto(origin)
        form=page.locator("#login")
        form.get_by_label("租户").fill(tenant)
        form.get_by_label("邮箱").fill("release_manager@example.test")
        form.get_by_label("密码").fill(secret)
        form.get_by_role("button",name="登录").click()
        page.get_by_role("navigation",name="项目").get_by_role("button",name="dispatch",exact=False).click()
        page.get_by_role("button",name="打开发布看板").click()
        page.get_by_role("button",name="Schema rollout",exact=False).click()
        picker=page.get_by_role("group",name="选择生产波次")
        first=picker.get_by_role("button",name="第 1 波",exact=False)
        first.focus()
        page.keyboard.press("Enter")
        expect(first).to_have_attribute("aria-pressed","true")
        card=page.locator(".train-waves .train-wave[open]").first
        page.set_viewport_size({"width":320,"height":900})
        assert page.evaluate("document.documentElement.scrollWidth===window.innerWidth")
        expect(card.locator("summary").first).to_contain_text("第 1 波")
        second=page.locator(".train-wave > summary").nth(1)
        second.click()
        expect(card.locator("summary").first).to_contain_text("第 2 波")
        page.locator(".train-wave > summary").first.click()
        observation=card.locator(".train-observation")
        observation.locator("summary").click()
        expect(observation).to_contain_text("最后样本")
        expect(observation.get_by_role("meter")).to_have_count(2)
        card.get_by_role("button",name="查询未知结果与节点回执" if state=="unknown" else "查看节点回执与调用时间线").click()
        report=card.locator(".wave-trace")
        expect(report).to_contain_text(execution["trace_id"])
        expect(report).to_contain_text("prod-00")
        expect(report).to_contain_text("结果未知" if state=="unknown" else "已回读")
        expect(report).to_contain_text(execution["targets"][0]["digest"])
        if state=="done":
            expect(report.locator(".train-digest").filter(has_text="实际回读")).to_contain_text(execution["targets"][0]["digest"])
        evidence_dir=Path(os.environ["DELIVERY_TRAIN_ADAPTER_DATA"]).parent
        report.screenshot(path=evidence_dir/f"wave-{state}.png")
        browser.close()


if __name__=="__main__":
    run(sys.argv[1],sys.argv[2])

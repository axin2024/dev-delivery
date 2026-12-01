"""Incident lifecycle against two web processes and an independently queried deployment provider."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
import json
import os
from time import sleep
from urllib.request import urlopen
from incident_http import send
from release_trains_http import instant


class ProductionIncident:
    def __init__(self, origin, peer, base, service, target, engineer, commander, reader, owner):
        self.origin, self.peer, self.base = origin, peer, base
        self.service, self.environment = service, int(target["scope"].split(":")[-1])
        self.engineer, self.commander, self.reader, self.owner = engineer, commander, reader, owner

    def open(self, actual):
        service_path = f"{self.base}/release-services/{self.service}"
        self.engineer.call(service_path+"/duty","POST",dict(officer_id=self.owner,starts_at=instant(-90),ends_at=instant(90)),201)
        self.source = self.engineer.call(service_path+f"/alert-sources/{self.environment}","POST",dict(revision=0),201)
        sleep(1.05)
        self.event = dict(fingerprint="production-timeouts",event_id="first-call",occurred_at=instant(0),metric="timeouts")
        with ThreadPoolExecutor(2) as pool:
            receipts = list(pool.map(lambda host:send(host,self.source,self.event),[self.origin,self.peer]))
        assert sum(r["replayed"] for r in receipts)==1 and receipts[0]["incident_id"]==receipts[1]["incident_id"]
        self.id = receipts[0]["incident_id"]
        self.path = f"{self.base}/incidents/{self.id}"
        assert self.engineer.call(self.path+"/acknowledge","POST")["officer_id"]==self.owner
        self.commander.call(self.path+"/impact","PUT",dict(impact="生产流量有请求超时"))
        data = self.reader.call(self.path)
        snapshots = {n["service_id"]:n for n in data["impact_snapshot"]["services"]}
        assert snapshots[self.service]["deployment"]["runtime"]["deployment_id"]==actual["deployment_id"]
        self.commander.call(self.path+f"/services/{self.service}/freeze","POST",dict(recovery_owner=self.owner,reason="阻止常规放量"))
        self.public = self.commander.call(self.path+"/notices","POST",dict(reference="initial",audience="public",phase="investigating",
            impact_type="errors",next_update=instant(30)),201)["public_id"]

    def approve(self,pin,sha):
        self.pin = dict(artifact_id=pin["artifact_id"],digest=pin["digest"],commit_sha=sha)
        path = self.path+f"/services/{self.service}"
        wrong = dict(self.pin,commit_sha="0"*40)
        assert self.engineer.call(path+"/hotfix","POST",wrong,409)["error"]=="incident_artifact_mismatch"
        assert not self.engineer.call(path+"/hotfix","POST",self.pin)["approved"]
        assert self.commander.call(path+"/approve-hotfix","POST",dict(self.pin,reason="核验两项流水线检查"))["approved"]

    def close(self,actual,build,evidence):
        closed = self.commander.call(self.path+"/restore","POST",dict(reason="连续两个生产窗口正常且已回读部署端"))
        original = self.reader.call(self.path)
        proof = original["recovery"]["evidence"][0]
        assert len(proof["windows"])==2 and proof["observed"]["deployment_id"]==actual["deployment_id"]
        assert proof["commit_sha"]==self.pin["commit_sha"] and proof["observed"]["traffic_bps"]==10000
        last = datetime.strptime(closed["recovered_at"],"%Y-%m-%d %H:%M:%S").replace(tzinfo=timezone.utc)
        earlier = last - timedelta(minutes=37)
        event = dict(self.event,event_id="queued-before-outage",occurred_at=earlier.strftime("%Y-%m-%dT%H:%M:%SZ"))
        assert send(self.peer,self.source,event)["incident_id"]==self.id
        notice = self.commander.call(self.path+"/notices","POST",dict(reference="recovered",audience="public",phase="restored",impact_type="normal"),201)
        assert notice["public_id"]==self.public
        with urlopen(self.peer+"/api/status/"+self.public) as response:public=json.load(response)
        assert set(public)=={"service","phase","impact_type","next_update"} and public["phase"]=="restored"
        task=self.commander.call(self.path+"/followups","POST",dict(reference="regression",owner_id=self.owner,title="验证超时修复构建",due_at=instant(120)),201)["id"]
        verify=self.path+f"/followups/{task}/verify"
        assert self.reader.call(verify,"POST",dict(build_id=build),403)["error"]=="followup_owner_required"
        assert self.engineer.call(verify,"POST",dict(build_id=build))["commit_sha"]==self.pin["commit_sha"]
        result=self.reader.call(self.path)
        assert result["duration_seconds"]==37*60 and result["recovered_at"]==closed["recovered_at"]
        assert result["followups"][0]["verified_build"]==build and len(result["events"])==2
        evidence.joinpath("incident-recovery.json").write_text(json.dumps(dict(incident=result,runtime=actual,public=public),ensure_ascii=False,indent=2),encoding="utf8")

    def hold_other_service(self,service,environment):
        service_path=f"{self.base}/release-services/{service}"
        source=self.engineer.call(service_path+f"/alert-sources/{environment}","POST",dict(revision=0),201)
        event=dict(self.event,event_id="parallel-incident",fingerprint="billing-delay",occurred_at=instant(0))
        incident=send(self.peer,source,event)["incident_id"]
        self.other_path=f"{self.base}/incidents/{incident}"
        self.commander.call(self.other_path+"/impact","PUT",dict(impact="独立服务发布审批暂停"))
        self.commander.call(self.other_path+f"/services/{service}/freeze","POST",dict(recovery_owner=self.owner,reason="等待此服务修复"))

    def verify_shared_dependency(self,other,upstream,actual):
        sleep(1.05)
        event=dict(self.event,event_id="after-catalog-change",fingerprint="current-topology",occurred_at=instant(0))
        incident=send(self.peer,self.source,event)["incident_id"]
        self.graph_path=f"{self.base}/incidents/{incident}"
        self.graph_id=incident
        graph=self.reader.call(self.graph_path)
        nodes={n["service_id"]:n for n in graph["impact_snapshot"]["services"]}
        assert nodes[other]["upstream_ids"]==nodes[self.service]["upstream_ids"]==[upstream]
        assert nodes[other]["deployment"] is None
        assert nodes[self.service]["deployment"]["runtime"]["candidate_digest"]==actual["candidate_digest"]

    def browser(self,origin,tenant,password,evidence):
        from playwright.sync_api import expect,sync_playwright
        with sync_playwright() as pw:
            browser=pw.chromium.launch(channel=os.getenv("DELIVERY_BROWSER_CHANNEL","chrome"))
            for width in (1440,390):
                page=browser.new_page(viewport=dict(width=width,height=900))
                errors=[]
                page.on("pageerror",lambda error:errors.append(str(error)))
                page.goto(origin)
                login=page.locator("#login")
                for label,value in (("租户",tenant),("邮箱","release_manager@example.test"),("密码",password)):
                    login.get_by_label(label).fill(value)
                login.get_by_role("button",name="登录").press("Enter")
                page.get_by_role("navigation",name="项目").get_by_role("button",name="dispatch",exact=False).press("Enter")
                page.get_by_role("button",name="打开事故工作台").click()
                page.locator("#incident-list button").filter(has_text=f"#{self.id} canary").click()
                detail=page.locator("#incident-detail")
                expect(detail).to_contain_text("2220 秒")
                detail.get_by_role("button",name="查看验证构建",exact=False).click()
                expect(page.locator("#snapshot-detail details[open]")).to_contain_text("run-2")
                detail.scroll_into_view_if_needed()
                page.screenshot(path=evidence/f"incident-{width}.png")
                officer=browser.new_page(viewport=dict(width=width,height=900))
                officer.goto(origin)
                sign=officer.locator("#login")
                for label,value in (("租户",tenant),("邮箱","engineer@example.test"),("密码",password)):
                    sign.get_by_label(label).fill(value)
                sign.get_by_role("button",name="登录").press("Enter")
                officer.get_by_role("navigation",name="项目").get_by_role("button",name="dispatch",exact=False).press("Enter")
                officer.get_by_role("button",name="打开事故工作台").click()
                officer.get_by_role("button",name="我的交班清单").click()
                officer.locator("#incident-list button").filter(has_text=f"#{self.graph_id} canary").click()
                with officer.expect_response(lambda res:res.url.endswith("/acknowledge")) as acknowledgement:
                    officer.get_by_role("button",name="值班员接手").click()
                assert acknowledgement.value.ok
                officer.close()
                page.locator("#incident-list button").filter(has_text=f"#{self.graph_id} canary").click()
                impact=detail.locator("details").filter(has=page.locator('textarea[name=impact]'))
                impact.locator("summary").click()
                impact.get_by_label("影响说明").fill(f"{width}px 实际部署时间线核对")
                impact.get_by_role("button",name="确认影响范围").click()
                expect(detail).to_contain_text("确认人 #")
                expect(detail).to_contain_text(f"{width}px 实际部署时间线核对")
                notice=detail.locator("details").filter(has=page.get_by_role("button",name="发布公开公告",exact=True,include_hidden=True))
                notice.locator("summary").click()
                notice.get_by_label("业务编号").fill(f"public-{width}")
                notice.get_by_label("下次更新",exact=False).fill(instant(30)[:16])
                notice.get_by_role("button",name="发布公开公告").click()
                expect(detail.get_by_role("link",name="查看公开服务状态")).to_be_visible()
                detail.scroll_into_view_if_needed()
                page.screenshot(path=evidence/f"incident-command-{width}.png")
                public=browser.new_page(viewport=dict(width=width,height=900))
                public.goto(origin+"/status/"+self.public)
                expect(public.locator("#status-phase")).to_have_text("已恢复")
                expect(public.locator("#status-service")).to_have_text("canary")
                assert not errors,errors
                page.close()
                public.close()
            browser.close()

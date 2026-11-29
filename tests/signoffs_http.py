"""Verify deployment-bound acceptance and the immutable delivery report."""

from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
import hashlib
import json
import os
from pathlib import Path
from threading import Barrier

from release_candidates_http import content
from testing_http import upload


def check_selection_browser(signer, deployment, trace, other, credentials, note):
    from playwright.sync_api import expect, sync_playwright

    tenant, _, password = credentials
    selected = trace["test_results"][0]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("DELIVERY_BROWSER_CHANNEL", "chrome"))
        for width in (1440, 390):
            page = browser.new_page(viewport={"width": width, "height": 900})
            page.goto(signer.origin)
            login = page.locator("#login")
            for label, value in (("租户", tenant), ("邮箱", "business@example.test"), ("密码", password)):
                login.get_by_label(label).fill(value)
            login.get_by_role("button", name="登录").press("Enter")
            page.get_by_role("navigation", name="项目").get_by_role("button", name="ship", exact=False).press("Enter")
            page.locator("#signoffs").get_by_role("button", name=f"· #{deployment} · 待完成签收").press("Enter")
            standard = page.locator("#signoff-criteria article").filter(has=page.get_by_role("heading", name=f"/ {trace['code']} v{trace['version']} · 待签收"))
            standard.get_by_role("button", name="填写业务结论", exact=True).press("Enter")
            editor = page.locator("#signoff-decision")
            expect(editor.get_by_label("业务结论")).to_be_focused()
            page.keyboard.press("Tab")
            expect(editor.get_by_label("结论与依据")).to_be_focused()
            page.keyboard.insert_text(note)
            group = editor.get_by_role("group", name="勾选此标准的验证证据", exact=True)
            option = group.get_by_role("checkbox", name=f"结果 #{selected['id']} · {selected['title']} v{selected['version']} · 报告 #{selected['report_id']}", exact=True)
            expect(group.get_by_role("checkbox", name=f"结果 #{other['id']} ·", exact=False)).to_have_count(0)
            assert group.get_by_role("checkbox").count() == len(trace["test_results"])
            page.keyboard.press("Tab")
            expect(option).to_be_focused()
            page.keyboard.press("Space")
            expect(option).to_be_checked()
            assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
            editor.screenshot(path=Path(os.environ["DELIVERY_SIGNOFF_BROWSER_EVIDENCE"]) / f"signoff-check-{width}.png")
            if width == 390:
                with page.expect_response(lambda response: response.request.method == "PUT" and response.url.endswith(f"/criteria/{trace['criterion_id']}")) as receipt:
                    editor.get_by_role("button", name="保存业务结论", exact=True).press("Enter")
                assert receipt.value.ok, receipt.value.text()
                assert receipt.value.request.post_data_json["evidence_result_ids"] == [selected["id"]]
                expect(page.locator("#signoff-criteria").get_by_text(f"已核对结果 #{selected['id']}", exact=True)).to_be_visible()
                signed = receipt.value.json()
            page.context.close()
        browser.close()
    return signed


def verify_signoff(base, baseline, plan, previous, production, owner, signer, tester, outside, fixture):
    prefix = f"{base}/signoffs"
    case = f"{prefix}/{production['id']}"
    report = case + "/report"
    date, header = baseline["criteria"]
    date_url = f"{case}/criteria/{date['criterion_id']}"
    header_url = f"{case}/criteria/{header['criterion_id']}"
    date_decision = dict(revision_id=date["revision_id"], decision="accepted", note="Dispatch date verified")
    block = dict(revision_id=header["revision_id"], decision="blocked", note="The business glossary still needs a review")
    due = (datetime.now(timezone.utc).date() + timedelta(days=7)).isoformat()
    waiver = dict(block, decision="waived", note="Operations accepted the existing abbreviation for this release",
                  responsible_id=fixture["engineer_id"], retest_due_on=due)

    assert not owner.call(case)["can_decide"] and signer.call(case)["can_decide"]
    assert outside.call(case, status=404)["error"] == "project_not_found"
    assert [row["id"] for row in signer.call(prefix)["items"]] == [previous["id"], production["id"]]
    assert signer.call(f"{prefix}/{production['promotion_source_id']}", status=404)["error"] == "signoff_deployment_not_found"
    assert signer.call(f"{prefix}/{previous['id']}/criteria/{date['criterion_id']}", "PUT", date_decision, 409)["error"] == "signoff_deployment_no_longer_current"
    assert owner.call(date_url, "PUT", date_decision, 403)["error"] == "project_business_signer_required"
    assert outside.call(report, status=404)["error"] == "project_not_found"
    assert signer.call(report, status=404)["error"] == "delivery_report_not_found"
    assert signer.call(date_url, "PUT", dict(date_decision, revision_id=header["revision_id"]), 422)["error"] == "signoff_criterion_outside_release"
    assert signer.call(header_url, "PUT", waiver, 422)["error"] == "signoff_waiver_requires_block_and_due_date"

    current = signer.call(case + "/report-preview")
    approved_ids = current["content"]["approval"]["result_ids"]
    traces = {item["criterion_id"]: item for item in current["content"]["criteria"]}
    assert current["content"]["candidate"]["manifest"]["commit_sha"] == fixture["commit_sha"]
    assert current["content"]["candidate"]["manifest"]["artifact_sha256"] == production["artifact_sha256"]
    assert current["content"]["approval"]["gate_digest"] == production["approved_gate_digest"]
    assert current["content"]["approval"]["approved_by"] == fixture["approval_delegate_id"]
    assert current["content"]["approval"]["delegated_by"] == fixture["approval_grantor_id"]
    assert current["content"]["approval"]["delegation_id"] == fixture["approval_delegation_id"]
    assert [leg["stage"] for leg in current["content"]["deployment"]] == ["production", "staging", "development"]
    assert current["content"]["deployment"][0]["id"] == production["id"]
    assert all(leg["completion_event_id"] for leg in current["content"]["deployment"])
    work = traces[date["criterion_id"]]["work_items"][0]
    assert work["id"] == fixture["task_id"] and traces[date["criterion_id"]]["requirement"]["id"] == fixture["requirement_id"]
    assert [link["matches_build_commit"] for link in work["git_links"]] == [0, 1]
    assert work["git_links"][-1]["commit_sha"] == fixture["commit_sha"]
    retest = traces[header["criterion_id"]]["defect_retests"][0]
    assert [retest[k] for k in ("id", "failed_result_id", "retest_result_id", "original_outcome")] == [
        fixture["defect_id"], fixture["failed_id"], fixture["retest_id"], "failed"]
    assert retest["used_for_gate"]
    assert next(result for result in traces[header["criterion_id"]]["test_results"])["id"] == fixture["retest_id"]

    failed_xml = b'<testsuite><testcase name="header"><failure message="After production"/></testcase></testsuite>'
    later = upload(tester, f"{base}/test-plans/{plan['id']}/reports", plan, 78, "post-production", failed_xml)
    assert not owner.call(f"{base}/candidates/{production['candidate_id']}")["approval_valid"]
    assert signer.call(case + "/report-preview")["content"]["approval"]["result_ids"] == approved_ids

    date_trace, header_trace = traces[date["criterion_id"]], traces[header["criterion_id"]]
    chosen, different = date_trace["test_results"][0], header_trace["test_results"][0]
    assert signer.call(date_url, "PUT", dict(date_decision, evidence_result_ids=[]), 422)["error"] == "signoff_evidence_required"
    assert signer.call(date_url, "PUT", dict(date_decision, evidence_result_ids=[str(chosen["id"])]), 422)["error"] == "invalid_signoff_evidence"
    assert signer.call(date_url, "PUT", dict(date_decision, evidence_result_ids=[different["id"]]), 422)["error"] == "signoff_evidence_outside_standard"
    latest_result = later["results"][0]["id"]
    assert signer.call(header_url, "PUT", dict(block, evidence_result_ids=[latest_result]), 422)["error"] == "signoff_evidence_outside_standard"
    if os.getenv("DELIVERY_SIGNOFF_BROWSER_EVIDENCE"):
        signed = check_selection_browser(signer, production["id"], date_trace, different, fixture["review_login"], date_decision["note"])
    else:
        signed = signer.call(date_url, "PUT", dict(date_decision, evidence_result_ids=[chosen["id"], chosen["id"]]))
    assert signed["decision"] == "accepted" and signed["signer_name"] == "business"
    assert signed["evidence_result_ids"] == [chosen["id"]] and signer.call(date_url)["items"] == [signed]
    assert fixture["peer"].call(date_url, "PUT", date_decision, 409)["details"]["decision_id"] == signed["id"]
    blocked = signer.call(header_url, "PUT", block)
    prior_digest = signer.call(case + "/report-preview")["digest"]
    rejected = signer.call(report, "POST", {"digest": prior_digest}, 409)
    assert rejected == {"error": "signoff_requires_resolution", "details": {"criterion_ids": [header["criterion_id"]]}}
    waiver["expected_decision_id"] = blocked["id"]
    assert signer.call(header_url, "PUT", dict(waiver, retest_due_on="2001-01-01"), 422)["error"] == "signoff_waiver_requires_block_and_due_date"
    exception = signer.call(header_url, "PUT", waiver)
    assert exception["responsible_name"] == "engineer" and exception["retest_due_on"] == due
    assert [row["decision"] for row in signer.call(header_url)["items"]] == ["blocked", "waived"]
    assert signer.call(report, "POST", {"digest": prior_digest}, 409)["error"] == "signoff_preview_changed"
    preview = signer.call(case + "/report-preview")
    frozen_decisions = {item["criterion_id"]: item["decision"] for item in preview["content"]["criteria"]}
    assert frozen_decisions[date["criterion_id"]]["evidence_result_ids"] == [chosen["id"]]
    assert "evidence_result_ids" not in frozen_decisions[header["criterion_id"]]
    assert owner.call(report, "POST", {"digest": preview["digest"]}, 403)["error"] == "project_business_signer_required"
    barrier = Barrier(2)

    def archive(client):
        barrier.wait(timeout=10)
        return client.call(report, "POST", {"digest": preview["digest"]}, 201)

    with ThreadPoolExecutor(max_workers=2) as pool:
        archived, replayed = pool.map(archive, [signer, fixture["peer"]])
    assert archived == replayed and archived["digest"] == preview["digest"]
    filename = f"delivery-report-{production['id']}.json"
    frozen = content(owner, report, filename=filename)
    assert hashlib.sha256(frozen).hexdigest() == archived["digest"] and json.loads(frozen) == preview["content"]
    assert signer.call(date_url, "PUT", dict(date_decision, expected_decision_id=signed["id"]), 409)["error"] == "signoff_report_archived"
    assert owner.call(f"{base}/candidates/{production['candidate_id']}")["state"] == "accepted"
    assert [item["action"] for item in owner.call(case + "/timeline")["items"]] == [
        "signoff_accepted", "signoff_blocked", "signoff_waived", "delivery_report_archived"]

    change = owner.call(base + "/changes", "POST", dict(baseline_id=baseline["id"], reason="Check the release signoff impact",
                        criteria=[dict(criterion_id=header["criterion_id"], title="Glossary review", statement="Use business names")]), 201)
    impact = change["impact"][0]
    assert [item["id"] for item in impact["signoff_items"]] == [exception["id"]] and "signoff_items" not in impact["missing_links"]
    assert content(signer, report, filename=filename) == frozen
    print("AC-13 and AC-14 passed: exact release evidence, named waivers, frozen reports, and serialized archive.")
    return archived["digest"]

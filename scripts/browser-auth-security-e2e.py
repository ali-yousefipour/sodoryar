#!/usr/bin/env python3
"""Exercise the actual HTTP session boundary and credential rotation on isolated CI."""
import hashlib
import json
import os
import re
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

origin = os.environ.get("SODORYAR_E2E_ORIGIN", "").rstrip("/")
assert urlparse(origin).hostname in ("127.0.0.1", "localhost")
assert os.environ.get("SODORYAR_INTEGRATION") == "1"
initial = "Temporary-Test-Passphrase-123!"
new = "CI-New-Persian-رمز-123!"
digits = str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", "01234567890123456789")

def login(ctx, username, password=initial):
    page = ctx.new_page()
    page.goto(origin+"/?page=login")
    figures = page.locator("#captchaQuestion span").all_text_contents()
    answer = sum(int(re.sub(r"\D", "", figures[i].translate(digits))) for i in (0, 2))
    page.locator("#loginUsername").fill(username)
    page.locator("#loginPassword").fill(password)
    page.locator("#loginCaptcha").fill(str(answer))
    page.locator(".login-submit").click()
    page.wait_for_url("**/?page=dashboard", timeout=15000)
    return page

def api(ctx, op, data=None):
    url = origin+"/?page=extension_api&op="+op
    if data is None:
        return ctx.request.get(url)
    return ctx.request.post(url, data=json.dumps(data), headers={"Content-Type":"text/plain;charset=UTF-8"})

def extension_login(ctx, username, password=initial):
    challenge = api(ctx, "challenge")
    assert challenge.ok and "set-cookie" not in challenge.headers
    c = challenge.json()
    shift = 256-int(c["difficulty"])
    for counter in range(1 << 25):
        if int.from_bytes(hashlib.sha256(f"{c['challenge']}:{counter}".encode()).digest(), "big") >> shift == 0:
            break
    else:
        raise AssertionError("proof not solved")
    login_response = api(ctx, "login", {"username":username, "password":password, "challenge":c["challenge"], "proof":str(counter)})
    assert login_response.ok and "set-cookie" not in login_response.headers
    return login_response.json()

with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, args=["--no-sandbox"])
    a = browser.new_context()
    page_a = login(a, "ci_auth_web_a")
    cookies_before = a.cookies()
    ext = extension_login(a, "ci_auth_web_b")
    assert a.cookies() == cookies_before, "extension changed the web cookie"
    token = ext["token"]
    base = api(a, "bootstrap", {"extensionToken":token})
    assert base.ok and base.json()["user"]["companyId"] == ext["user"]["companyId"]
    assert base.json()["user"]["name"] == "CI Auth Web B"
    catalog = api(a, "catalog", {"extensionToken":token})
    assert catalog.ok
    assert "CI E2E Service A" not in [s["title"] for s in catalog.json()["services"]]
    # Explicit registration must write the shared registry and preserve canonical data on retry.
    prefix="997123456"
    remainder=sum(int(d)*(10-i) for i,d in enumerate(prefix))%11
    code=prefix+str(remainder if remainder<2 else 11-remainder)
    missing=api(a,"lookup",{"extensionToken":token,"nationalCode":code})
    assert missing.ok and not missing.json()["found"]
    assert "خط آزمایشی" in missing.json()["lines"]
    driver_payload={"nationalCode":code,"first_name":"CI Registry","last_name":"Extension","mobile":"۰۹۱۲۳۴۵۶۷۸۹","line_area":"خط آزمایشی"}
    assert api(a,"register_driver",driver_payload).status==401
    assert api(a,"register_driver",dict(driver_payload,extensionToken=token,mobile="123")).status==422
    assert api(a,"register_driver",dict(driver_payload,extensionToken=token,line_area="unknown-ci-line")).status==422
    assert not api(a,"lookup",{"extensionToken":token,"nationalCode":code}).json()["found"]
    created=api(a,"register_driver",dict(driver_payload,extensionToken=token))
    assert created.status==201 and created.json()["found"] and not created.json()["duplicate"]
    retry=api(a,"register_driver",dict(driver_payload,extensionToken=token,first_name="Overwrite forbidden"))
    assert retry.status==200 and retry.json()["duplicate"]
    assert retry.json()["driver"]["first_name"]=="CI Registry"
    confirmed=api(a,"lookup",{"extensionToken":token,"nationalCode":code})
    assert confirmed.ok and confirmed.json()["driver"]["last_name"]=="Extension"
    assert set(confirmed.json()["driver"])=={"national_code","first_name","last_name"}
    # The web cookie in company A is not affected by the authenticated extension in B.
    assert a.cookies()==cookies_before
    print("PASS HTTP driver registration, invalid mobile/line rejection, shared registry lookup and duplicate protection")
    page_a.goto(origin+"/?page=profile")
    assert "CI Auth Web A" in page_a.locator(".profile-identity").inner_text()
    anon = browser.new_context()
    ext2 = extension_login(anon, "ci_auth_web_b")
    assert anon.cookies() == [], "extension created a persistent PHP session"
    assert api(anon, "logout", {"extensionToken":ext2["token"]}).ok
    assert api(anon, "bootstrap", {"extensionToken":ext2["token"]}).status == 401
    assert api(anon,"register_driver",dict(driver_payload,extensionToken=ext2["token"])).status==401
    b = browser.new_context()
    page_b = login(b, "ci_auth_web_b")
    page_b.goto(origin+"/?page=profile")
    form = page_b.locator("form").filter(has=page_b.locator('input[name="action"][value="password"]'))
    old_csrf = form.locator('input[name="csrf"]').input_value()
    # A direct user-management POST cannot bypass administrator reauthentication.
    denied = b.request.post(origin+"/?page=users", form={
        "csrf":old_csrf,"action":"edit","user_id":str(ext["user"]["userId"]),
        "full_name":"CI Auth Web B","username":"ci_auth_web_b","role":"company_admin",
        "is_active":"1","new_password":"Unauthorized-CI-reset-123!",
        "new_password_confirm":"Unauthorized-CI-reset-123!","admin_current_password":""
    })
    assert api(a, "bootstrap", {"extensionToken":token}).ok, "reset without fresh proof invalidated existing token"
    assert denied.status < 500
    old_cookie = b.cookies()
    form.locator('input[name="current_password"]').fill(initial)
    form.locator('input[name="new_password"]').fill(new)
    form.locator('input[name="new_password_confirm"]').fill(new)
    form.locator("button").click()
    page_b.wait_for_url("**/?page=profile", timeout=15000)
    assert form.locator('input[name="csrf"]').input_value() != old_csrf
    assert b.cookies() != old_cookie
    assert api(a, "bootstrap", {"extensionToken":token}).status == 401
    old_form = b.request.post(origin+"/?page=profile", form={"csrf":old_csrf,"action":"logout_all"}, max_redirects=0)
    assert old_form.status == 419
    assert "CI Auth Web A" in page_a.locator(".profile-identity").inner_text()
    print("PASS HTTP extension/web isolation, token logout, cross-tenant catalog, password revocation and CSRF rotation")
    # The administrator's credential is different from the target's. The reset
    # dialog requires only the new password twice and the ACTING admin's password.
    target_old="CI-Target-Original-Password-987!"
    target_new="CI-Target-Replacement-Password-543!"
    target_ctx=browser.new_context()
    target_page=login(target_ctx,"ci_auth_reset_target",target_old)
    target_token=extension_login(browser.new_context(),"ci_auth_reset_target",target_old)["token"]
    page_b.goto(origin+"/?page=users")
    reset_row=page_b.locator("tr[data-sy-user-row]").filter(has_text="ci_auth_reset_target")
    reset_row.get_by_role("button",name="بازنشانی رمز",exact=True).click()
    reset_dialog=page_b.locator("dialog[open]").filter(has=page_b.locator('input[name="action"][value="reset_user_password"]'))
    assert reset_dialog.is_visible()
    reset_form=reset_dialog.locator("form")
    assert set(reset_form.locator('input[type="password"]').evaluate_all("(nodes)=>nodes.map(n=>n.name)"))=={"new_password","new_password_confirm","admin_current_password"}
    reset_id=reset_form.locator('input[name="user_id"]').input_value()
    reset_csrf=reset_form.locator('input[name="csrf"]').input_value()
    payload={"action":"reset_user_password","user_id":reset_id,"new_password":target_new,"new_password_confirm":target_new,"csrf":reset_csrf}
    # Neither a missing admin proof nor supplying the target's old password works.
    assert b.request.post(origin+"/?page=users",form=dict(payload,admin_current_password="")).status<500
    assert b.request.post(origin+"/?page=users",form=dict(payload,admin_current_password=target_old)).status<500
    assert api(target_ctx,"bootstrap",{"extensionToken":target_token}).ok
    a_csrf=page_a.locator('form').filter(has=page_a.locator('input[name="action"][value="password"]')).locator('input[name="csrf"]').input_value()
    denied=a.request.post(origin+"/?page=users",form=dict(payload,csrf=a_csrf,admin_current_password=initial,company_id=ext["user"]["companyId"]))
    assert denied.status<500
    assert api(target_ctx,"bootstrap",{"extensionToken":target_token}).ok, "cross-company reset modified target"
    reset_form.locator('input[name="new_password"]').fill(target_new)
    reset_form.locator('input[name="new_password_confirm"]').fill(target_new)
    reset_form.locator('input[name="admin_current_password"]').fill(new)
    reset_form.locator('button[type="submit"]').click()
    page_b.wait_for_url("**/?page=users",timeout=15000)
    assert api(target_ctx,"bootstrap",{"extensionToken":target_token}).status==401
    target_page.goto(origin+"/?page=profile")
    target_page.wait_for_url("**/?page=login",timeout=15000)
    target_fresh=browser.new_context()
    login(target_fresh,"ci_auth_reset_target",target_new)
    assert extension_login(browser.new_context(),"ci_auth_reset_target",target_new)["user"]["name"]=="CI Reset Target"
    # The acting admin stays authenticated and their credentials were not overwritten.
    page_b.goto(origin+"/?page=profile")
    assert "CI Auth Web B" in page_b.locator(".profile-identity").inner_text()
    # Global manager reset is restricted to that company's administrator and works
    # without knowing that manager's previous password.
    super_ctx=browser.new_context()
    super_page=login(super_ctx,"ci_sms_super")
    super_page.goto(origin+"/?page=companies")
    company_row=super_page.locator("tr[data-company-row]").filter(has_text="ci-tenant-a")
    company_id=company_row.locator('form input[name="company_id"]').first.input_value()
    manager_dialog_id=company_row.get_by_role("button",name="بازنشانی رمز مدیر",exact=True).get_attribute("data-dialog-open")
    manager_username=super_page.locator("#companyEdit"+company_id+' input[name="manager_username"]').input_value()
    company_row.get_by_role("button",name="بازنشانی رمز مدیر",exact=True).click()
    manager_form=super_page.locator("#"+manager_dialog_id+" form")
    assert manager_form.is_visible()
    manager_new="CI-Global-Manager-Reset-456!"
    manager_form.locator('input[name="new_password"]').fill(manager_new)
    manager_form.locator('input[name="new_password_confirm"]').fill(manager_new)
    manager_form.locator('input[name="admin_current_password"]').fill(initial)
    manager_form.locator('button[type="submit"]').click()
    super_page.wait_for_url("**/?page=companies",timeout=15000)
    login(browser.new_context(),manager_username,manager_new)
    print("PASS admin reset without target password, distinct admin proof, tenant boundary, web/token revocation, and superadmin manager reset")
    browser.close()

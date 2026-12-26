#!/usr/bin/env python3
"""Exercise new screens through real PHP sessions; never send real SMS."""
import importlib.util
import hashlib
import pathlib
import re
from playwright.sync_api import expect, sync_playwright

spec=importlib.util.spec_from_file_location("financial_e2e",pathlib.Path(__file__).with_name("browser-financial-e2e.py"))
financial=importlib.util.module_from_spec(spec)
spec.loader.exec_module(financial)
ORIGIN,OUTPUT=financial.ORIGIN,financial.OUTPUT

def open_page(page,route):
    response=page.goto(f"{ORIGIN}/?{route}",wait_until="domcontentloaded")
    assert response and response.status==200, f"Unexpected response on {route}"
    assert not page.get_by_text("Fatal error",exact=False).count(),f"PHP error on {route}"

def register(page,prefix):
    open_page(page,"page=correspondence&box=registry")
    form=page.locator("form").filter(has=page.locator('input[name="action"][value="registry"]'))
    options=form.locator('select[name="desk_user_id"] option')
    matches=options.filter(has_text=re.compile(r"CI\s+E[2۲٢]E\s+Manager\s+"+prefix[-1],re.I))
    assert matches.count()==1, f"Expected one registry manager; options: {options.all_text_contents()}"
    form.locator('select[name="desk_user_id"]').select_option(value=matches.first.get_attribute("value"))
    form.locator('input[name="prefix"]').fill(prefix)
    form.locator("button").click()
    page.wait_for_url("**/?page=correspondence")

def main():
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=["--no-sandbox","--disable-dev-shm-usage"])
        ca,a=financial.log_in(browser,"ci_manager_a")
        cb,b=financial.log_in(browser,"ci_manager_b")
        a.set_viewport_size({"width":1440,"height":900})
        b.set_viewport_size({"width":390,"height":844})
        responsive_routes=[("page=registry_import","ورود و به‌روزرسانی اطلاعات","registry-import"),("page=registry_reference&kind=insurance","بیمه","registry-insurance"),("page=sms_settings","تنظیمات وب‌سرویس پیامک","sms-settings"),("page=sms_center","مرکز ارسال پیامک","sms-center"),("page=correspondence","اتوماسیون اداری","correspondence"),("page=correspondence&box=search","اتوماسیون اداری","correspondence-search"),("page=sms_reports","گزارش پیامک‌های ارسالی","sms-reports")]
        for route,title,artifact in responsive_routes:
            open_page(a,route)
            expect(a.get_by_role("heading",name=title,exact=True).first).to_be_visible()
            for width in (360,390,768,1024,1440,1920):
                a.set_viewport_size({"width":width,"height":900})
                assert a.evaluate("document.documentElement.scrollWidth <= innerWidth + 2"),f"{artifact} viewport overflow {width}"
                if width in (390,1440):a.screenshot(path=str(OUTPUT/f"{artifact}-{width}.png"),full_page=True)
        # The central bank's line must be selectable even without a customer assignment.
        central_key="registry-line:"+hashlib.sha256("خط سراسری فقط".encode()).hexdigest()
        for tab in ("normal","taxi_license","operation_license","insurance","inspection","reminders"):
            open_page(b,f"page=sms_center&tab={tab}")
            selector=b.locator('select[name="lines[]"]').first
            if tab=="normal":
                expect(selector).to_be_hidden()
                expect(selector).to_be_disabled()
                b.locator('select[name="audience_mode"]').select_option("lines")
            expect(selector).to_be_visible()
            expect(selector).to_be_enabled()
            assert selector.locator(f'optgroup[label="بانک مرکزی رانندگان"] option[value="{central_key}"]').count()==1, f"Missing central line in {tab}"
            assert selector.select_option(value=central_key)==[central_key], f"Central line not selectable in {tab}"
            assert b.evaluate("document.documentElement.scrollWidth <= innerWidth + 2"),f"Line selection overflow in {tab}"
        open_page(a,"page=sms_center&tab=normal")
        assert a.locator(f'select[name="lines[]"] option[value="{central_key}"]').count()==0, "Restricted company can see unlinked central lines"
        open_page(b,"page=sms_reports")
        expect(b.get_by_role("heading",name="گزارش پیامک‌های ارسالی",exact=True)).to_be_visible()
        assert b.locator('select[name="company_id"]').count()==0, "Tenant report exposed company selector"
        export=b.request.get(f"{ORIGIN}/?page=sms_reports&export=xlsx")
        assert export.ok and export.body().startswith(b"PK"), "SMS report XLSX export failed"
        cg,g=financial.log_in(browser,"ci_sms_super")
        open_page(g,"page=companies")
        company=g.locator("[data-company-row]").filter(has_text="ci-tenant-b")
        expect(company).to_have_count(1)
        def set_scope(value):
            company.get_by_role("button",name="دسترسی پیامک").click()
            dialog=g.locator('dialog[open]').filter(has=g.locator('select[name="registry_scope"]'))
            expect(dialog).to_be_visible()
            dialog.locator('select[name="registry_scope"]').select_option(value)
            dialog.get_by_role("button",name="ذخیره دسترسی").click()
            g.wait_for_url("**/?page=companies")
            expect(g.get_by_text("دسترسی بانک رانندگان برای ارسال پیامک ذخیره شد؛",exact=False)).to_be_visible()
        set_scope("company")
        open_page(b,"page=sms_center&tab=normal")
        assert b.locator(f'select[name="lines[]"] option[value="{central_key}"]').count()==0,"Revoked company still sees unlinked line"
        set_scope("global")
        open_page(g,"page=sms_reports")
        expect(g.locator('select[name="company_id"]')).to_be_visible()
        cg.close()
        # No account or worker is configured for the disposable financial fixture.
        open_page(a,"page=registry_reference&kind=insurance")
        form=a.locator("form").filter(has=a.locator('input[name="action"][value="preview"]'))
        date_display=form.locator('.sy-import-reference input')
        assert date_display.get_attribute("readonly") is not None,"Import reference date must be automatic and read-only"
        assert re.fullmatch(r"[۰-۹]{4}/[۰-۹]{2}/[۰-۹]{2}",date_display.input_value()),"Import reference date must show today's Jalali date"
        prefix="001234567"
        checksum=sum(int(x)*(10-i) for i,x in enumerate(prefix))%11
        code=prefix+str(checksum if checksum<2 else 11-checksum)
        csv=f"Identifier,Vehicle,Policy,Expires\n{code},1HGCM82633A004353,CI-INSURANCE,2090-01-01\n"
        form.locator('input[type="file"]').set_input_files({"name":"mapping.csv","mimeType":"text/csv","buffer":csv.encode()})
        form.locator("button").click()
        expect(a.locator('select[name="mapping[national_code]"]')).to_be_visible()
        for key,value in {"national_code":"0","vin":"1","document_number":"2","expiry_date":"3"}.items():
            a.locator(f'select[name="mapping[{key}]"]').select_option(value)
        a.locator('button[value="map_columns"]').click()
        expect(a.locator('button[value="apply"]')).to_be_visible()
        a.locator('button[value="apply"]').click()
        expect(a.get_by_text("آخرین ایمپورت موفق:",exact=False).first).to_be_visible()
        open_page(b,"page=registry_reference&kind=insurance")
        expect(b.get_by_text("آخرین ایمپورت موفق:",exact=False).first).not_to_contain_text("ثبت نشده")
        register(a,"E2EA")
        register(b,"E2EB")
        open_page(a,"page=correspondence&box=new")
        wizard=a.locator(".correspondence-compose-wizard")
        expect(wizard).to_be_visible()
        registered_type=wizard.locator(".correspondence-type-card").filter(has_text="نامه رسمی ثبت‌شده")
        expect(registered_type).to_have_count(1)
        registered_type.click()
        form=a.locator("form").filter(has=a.locator('input[name="action"][value="save"]'))
        expect(form).to_be_visible()
        form.locator('input[name="subject"]').fill("CI rich cross-company letter")
        form.get_by_role("tab",name="متن نامه").click()
        editor=form.locator("[data-letter-content]")
        expect(editor).to_be_visible()
        editor.fill("نامه آزمایشی بین شرکت‌ها")
        form.get_by_role("tab",name="مشخصات نامه").click()
        dest=form.locator('select[name="to[]"] option').filter(has_text=re.compile(r"^دبیرخانه "))
        # Fixture has multiple companies; choose the named company B using the recipient label from its own settings.
        choices=dest.all_text_contents()
        selected=next((label for label in choices if re.search(r"(?:Tenant B|CI.*B|شرکت.*ب)",label,re.I)),None)
        if selected is None:
            raise AssertionError(f"No B registry choice: {choices}")
        form.locator('select[name="to[]"]').select_option(label=selected)
        form.get_by_role("button",name="ذخیره پیش‌نویس").first.click()
        a.wait_for_url(re.compile(r"page=correspondence&id=\d+"))
        letter_id=re.search(r"id=(\d+)",a.url).group(1)
        open_page(b,f"page=correspondence&id={letter_id}")
        expect(b.get_by_text("نامه یافت نشد یا در محدوده دسترسی شما نیست.",exact=True)).to_be_visible()
        a.locator('button[value="submit"]').click()
        expect(a.locator('button[value="issue"]')).to_be_visible()
        a.locator('button[value="issue"]').click()
        expect(a.get_by_text("CI rich cross-company letter",exact=True)).to_be_visible()
        open_page(b,f"page=correspondence&id={letter_id}")
        expect(b.get_by_text("نامه آزمایشی بین شرکت‌ها",exact=True)).to_be_visible()
        b.get_by_role("button",name="علامت‌گذاری به‌عنوان خوانده‌نشده").click()
        b.wait_for_url("**/?page=correspondence&box=unread")
        expect(b.get_by_role("link",name=re.compile("CI rich cross-company letter"))).to_be_visible()
        open_page(b,"page=correspondence&box=search&q=CI%20rich%20cross-company%20letter&read_state=unread")
        expect(b.get_by_role("link",name=re.compile("CI rich cross-company letter"))).to_be_visible()
        for width in (360,390,768,1024,1440,1920):
            b.set_viewport_size({"width":width,"height":844})
            assert b.evaluate("document.documentElement.scrollWidth <= innerWidth + 2"),f"Correspondence viewport overflow {width}"
        pdf=b.request.get(f"{ORIGIN}/?page=correspondence&id={letter_id}&export=pdf")
        assert pdf.ok and pdf.body().startswith(b"%PDF"),"PDF export failed"
        docx=b.request.get(f"{ORIGIN}/?page=correspondence&id={letter_id}&export=docx")
        assert docx.ok and docx.body().startswith(b"PK"),"DOCX export failed"
        b.screenshot(path=str(OUTPUT/"correspondence-issued.png"),full_page=True)
        open_page(a,f"page=correspondence&id={letter_id}")
        expect(a.get_by_role("heading",name="وضعیت دریافت و مشاهده گیرندگان")).to_be_visible()
        co,o=financial.log_in(browser,"ci_expense_none")
        response=o.goto(f"{ORIGIN}/?page=correspondence")
        assert response and response.status==403,"Unauthorized operator accessed automation"
        co.close();cb.close();ca.close();browser.close()
    print("Registry mapping, correspondence search/read state, shared visibility, workflow, exports and route RBAC passed.")

if __name__=="__main__":
    main()


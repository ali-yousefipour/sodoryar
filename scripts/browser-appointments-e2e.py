"""Real appointment UI/audio/API checks, guarded to the existing disposable localhost server."""
import uuid
import zipfile
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright, expect
shared=run_path(str(Path(__file__).with_name('browser-financial-e2e.py')))
ORIGIN,OUTPUT,log_in=shared['ORIGIN'],shared['OUTPUT'],shared['log_in']


def main():
    with sync_playwright() as p:
        browser=p.chromium.launch()
        context,page=log_in(browser,"ci_manager_a")
        page.goto(f"{ORIGIN}/?page=appointments")
        expect(page.locator(".appointment-workspace")).to_be_visible()
        assert page.locator('input[name="display_show_person"]').count()==1
        assert page.locator('input[name="display_count"]').count()==1
        assert page.locator('select[name="audio_mode"]').count()==1
        branch=page.locator('.appointment-toolbar select[name="branch_id"]').input_value()
        page.locator('.appointment-admin summary').click()
        booth_form=page.locator('form').filter(has=page.locator('[name="action"][value="appointment_booth_save"]')).first
        booth_user=booth_form.locator('[name="user_id"]').input_value()
        booth_form.locator('[name="appointment_booth"]').fill('8')
        booth_form.get_by_role('button',name='ذخیره باجه کاربر',exact=True).click()
        page.locator('.appointment-admin summary').click()
        saved_booth=page.locator('form').filter(has=page.locator(f'[name="user_id"][value="{booth_user}"]')).filter(has=page.locator('[name="action"][value="appointment_booth_save"]'))
        assert saved_booth.locator('[name="appointment_booth"]').input_value().translate(str.maketrans('۰۱۲۳۴۵۶۷۸۹','0123456789'))=='8'
        service=page.locator('form').filter(has=page.locator('[name="action"][value="appointment_service"]'))
        service.locator('[name="title"]').fill('CI appointment QA service')
        service.locator('[name="queue_code"]').fill('QAE')
        service.get_by_role('button',name='افزودن خدمت').click()
        page.locator('.appointment-admin summary').click()
        page.get_by_role('button',name='ساخت یا بازیابی پیوندها',exact=True).click()
        with context.expect_page() as popup:
            page.get_by_role('link',name='پیجر و آزمون صدا',exact=True).click()
        pager=popup.value;pager.wait_for_load_state()
        pager.get_by_role('button',name='آزمون و فعال‌سازی صدا',exact=True).click()
        expect(pager.locator('[data-queue-audio]')).to_contain_text('صوت ضبط‌شده فعال است',timeout=45000)
        issue=page.locator('[data-appointment-person]')
        issue.locator('[name="service_id"]').select_option(label='CI appointment QA service')
        issue.locator('[name="person_mode"]').select_option('identified')
        issue.locator('[name="driver_type"]').select_option('visitor')
        issue.locator('[name="national_code"]').fill('0013546529')
        issue.get_by_role('button',name='جستجوی مراجعه‌کننده',exact=True).click()
        expect(issue.locator('[data-person-new]')).to_be_visible()
        issue.locator('[data-person-new]').click()
        issue.locator('[data-person-first]').fill('CI synthetic visitor')
        issue.locator('[data-person-last]').fill('Queue QA')
        issue.locator('[data-person-confirm]').click()
        issue.get_by_role('button',name='صدور و افزودن به صف').click()
        row=page.locator('[data-appointment-live] tr').filter(has_text='CI synthetic visitor')
        expect(row).to_be_visible()
        number=row.locator('td').first.inner_text()
        row.get_by_role('button',name='فراخوان',exact=True).click()
        expect(pager.locator('[data-queue-pending]')).to_contain_text('۰ فراخوان',timeout=45000)
        expect(pager.locator('[data-queue-audio]')).to_contain_text('با موفقیت پخش شد',timeout=45000)
        assert 'CI synthetic visitor' not in pager.locator('body').inner_text()
        token=pager.locator('[data-queue-token]').get_attribute('data-queue-token')
        public=context.request.get(f"{ORIGIN}/?page=queue_events&token={token}").json()
        assert all(set(r)=={'number','booth','status','service','operator'} for r in public['current'])
        page.locator('.appointment-admin summary').click()
        design=page.locator('form').filter(has=page.locator('[name="action"][value="appointment_display_save"]'))
        design.locator('[name="display_title"]').fill('CI public queue')
        design.locator('[name="display_show_person"]').check()
        design.locator('[name="display_show_booth"]').check()
        design.get_by_role('button',name='ذخیره طراحی',exact=True).click()
        named=context.request.get(f"{ORIGIN}/?page=queue_events&token={token}").json()
        assert any(r.get('person')=='CI synthetic visitor Queue QA' for r in named['current'])
        assert all(set(r)<={'number','booth','status','service','person','operator'} for r in named['current'])
        pager.reload()
        expect(pager.locator('.queue-person')).to_contain_text('CI synthetic visitor Queue QA')
        expect(pager.locator('.queue-ticket').filter(has_text='CI synthetic visitor Queue QA').locator('.queue-booth')).to_contain_text('(')
        assert 'QAE-' not in pager.locator('.queue-current').inner_text()
        expect(pager.locator('.queue-guide')).to_contain_text('چگونه نوبت بگیریم')

        row=page.locator('[data-appointment-live] tr').filter(has_text='CI synthetic visitor')
        row.get_by_role('button',name='شروع خدمت',exact=True).click()
        row=page.locator('[data-appointment-live] tr').filter(has_text='CI synthetic visitor')
        row.get_by_role('button',name='اتمام خدمت',exact=True).click()
        with page.expect_download() as downloaded:
            page.get_by_role('button',name='خروجی اکسل',exact=True).click()
        path=downloaded.value.path()
        with zipfile.ZipFile(path) as workbook:
            content=''.join(workbook.read(n).decode('utf8') for n in workbook.namelist() if n.endswith('.xml'))
            assert 'CI synthetic visitor' in content and 'کاربر خدمت‌دهنده' in content
        for width in [390,1366]:
            pager.set_viewport_size({'width':width,'height':844})
            pager.screenshot(path=str(OUTPUT/f'queue-display-{width}.png'),full_page=True)
            signage_overflow=pager.evaluate("() => [...document.querySelectorAll('main,main *')].map(el=>({tag:el.tagName,cls:el.className,left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right})).filter(r=>r.right>innerWidth+1||r.left< -1).slice(0,12)")
            assert pager.evaluate('document.documentElement.scrollWidth<=window.innerWidth+1'),str(signage_overflow)
            page.set_viewport_size({'width':width,'height':844})
            page.evaluate("window.scrollTo({top:0,left:0,behavior:'instant'})")
            page.screenshot(path=str(OUTPUT/f'appointments-{width}.png'),full_page=True)
            overflow=page.evaluate("""() => [...document.querySelectorAll('.appointment-workspace, .appointment-workspace *')].map(el=>({tag:el.tagName,cls:el.className,left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right,width:el.getBoundingClientRect().width})).filter(r=>r.right>innerWidth+1||r.left< -1).slice(0,15)""")
            assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth+1'), str(overflow)
            if width==390:
                region=page.locator('[data-appointment-live]')
                assert region.locator('.table-wrap').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1'), 'Mobile queue actions must not need horizontal scrolling'
        # Existing session-to-extension bridge; do not print the disposable bearer.
        page.goto(f'{ORIGIN}/?page=sms_center&tab=inbox')
        invalid=page.locator('section.card').filter(has=page.locator('h3')).filter(has_text='invalid')
        expect(invalid).to_be_visible()
        route=invalid.locator('select[name="route"]')
        assert route.input_value()=='','Ambiguous incoming SMS must not default to a branch/service'
        selected=route.locator('option:not([value=""])').first.get_attribute('value')
        route.select_option(selected)
        invalid.get_by_role('button',name='تأیید و صدور نوبت',exact=True).click()
        expect(page.locator('section.card').filter(has=page.locator('h3')).filter(has_text='invalid')).to_contain_text('نوبت صادر شد')
        page.goto(f'{ORIGIN}/?page=appointments&branch_id={branch}')
        auth=context.request.post(f'{ORIGIN}/?page=extension_api&op=web_session',headers={'Origin':'https://taxiranico.ir'}).json()
        assert 'token' in auth
        snapshot=context.request.post(f'{ORIGIN}/?page=extension_api&op=queue',data={'extensionToken':auth['token'],'branchId':branch}).json()
        assert 'rows' in snapshot and 'booth' in snapshot
        issue=page.locator('[data-appointment-person]')
        issue.locator('[name="service_id"]').select_option(label='CI appointment QA service')
        issue.get_by_role('button',name='صدور و افزودن به صف').click()
        snapshot=context.request.post(f'{ORIGIN}/?page=extension_api&op=queue',data={'extensionToken':auth['token'],'branchId':branch}).json()
        waiting=next(r for r in snapshot['rows'] if r['status']=='waiting')
        call={'extensionToken':auth['token'],'branchId':branch,'appointmentId':waiting['id'],'operation':'call','requestKey':uuid.uuid4().hex}
        first=context.request.post(f'{ORIGIN}/?page=extension_api&op=queue_call',data=call).json()
        retry=context.request.post(f'{ORIGIN}/?page=extension_api&op=queue_call',data=call).json()
        assert first.get('ok') and first==retry,'Extension call retry was not idempotent'
        # The private live endpoint must reject CSRF independently of browser UI.
        denied=context.request.post(f'{ORIGIN}/?page=appointment_queue',form={'branch_id':branch,'csrf':'invalid'})
        assert denied.status==419
        other,foreign=log_in(browser,'ci_manager_b')
        foreign.goto(f'{ORIGIN}/?page=appointments')
        csrf=foreign.locator('input[name="csrf"]').first.input_value()
        denied=other.request.post(f'{ORIGIN}/?page=appointment_queue',form={'branch_id':branch,'csrf':csrf})
        assert denied.status==422 and 'CI synthetic visitor' not in denied.text()
        other.close();context.close();browser.close()
    print('PASS: real appointment issue/person modal, recorded WAV playback, service lifecycle, private XLSX, responsive UI, extension queue and CSRF/tenant rejection')


if __name__=='__main__':
    main()

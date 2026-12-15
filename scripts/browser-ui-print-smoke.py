#!/usr/bin/env python3
"""Real Chromium smoke tests for checked-in financial UI and print styles.

Runs against synthetic financial data, never production credentials or records.
Print paper sizes validate browser CSS output, not physical printer calibration.
"""
from __future__ import annotations

import pathlib
import re
import sys

from playwright.sync_api import sync_playwright

ROOT = pathlib.Path(__file__).resolve().parent.parent


def number(value: str) -> int:
    table = str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", "01234567890123456789")
    return int(re.sub(r"\D", "", value.translate(table)) or "0")


def media_width(pdf: bytes) -> float:
    sizes = re.findall(rb"/MediaBox\s*\[\s*0\s+0\s+([0-9.]+)\s+([0-9.]+)\s*\]", pdf)
    if not sizes:
        raise AssertionError("Chromium PDF did not contain a measurable page size")
    widths = [float(width) for width, _ in sizes]
    if max(widths) - min(widths) > 0.5:
        raise AssertionError("Printed document mixed different paper widths")
    return widths[0]


def fixture() -> str:
    style = "\n".join(
        (ROOT / file).read_text(encoding="utf-8")
        for file in (
            "public/assets/ux-unified.css",
            "public/assets/invoice-redesign.css",
            "public/assets/print-engine.css",
        )
    )
    rows = "".join(f"<tr><td>خدمت شماره {i}</td><td>۱۲٬۳۴۵ تومان</td></tr>" for i in range(90))
    return f"""<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <style>{style}</style></head><body>
    <main class="main-wrap"><div class="content">
      <p data-test-latin-id>CI E2E Service A</p>
      <form class="invoice-form" id="invoiceCreateForm">
        <fieldset class="invoice-services invoice-panel" data-invoice-services>
          <input type="search" data-service-search aria-label="جستجوی خدمت">
          <button type="button" data-service-clear hidden>پاک کردن</button>
          <span data-service-count></span><span data-service-selected></span>
          <strong data-service-total></strong>
          <p data-service-empty hidden>خدمتی پیدا نشد</p>
          <label data-service-option data-service-title="خدمت آزمایشی">
            <input type="checkbox" data-service-price="12345" value="1">
            خدمت آزمایشی
          </label>
        </fieldset>
        <fieldset class="invoice-extras invoice-panel">
          <div id="extraInvoiceItems"></div>
          <button type="button" data-add-invoice-item>افزودن آیتم دیگر</button>
        </fieldset>
        <span class="jalali-field"><input type="hidden" name="invoice_date" value="2026-11-22" data-jalali-iso>
          <button type="button" data-jalali-open>انتخاب تاریخ</button></span>
        <button class="invoice-submit" type="submit">ثبت فاکتور</button>
      </form>
      <button type="button" data-dialog-open="smokeDialog">نمایش مودال</button>
      <dialog class="app-dialog" id="smokeDialog"><h2>تست مودال</h2>
        <button type="button" data-dialog-close>بستن</button></dialog>
      <div class="receipt card receipt-thermal receipt-roll-72">
        <div class="receipt-toolbar"><button type="button" data-print-receipt>چاپ</button></div>
        <h1>فاکتور نمونه صدوریار</h1>
        <table><thead><tr><th>خدمت</th><th>مبلغ</th></tr></thead>
          <tbody>{rows}</tbody></table>
      </div>
    </div></main></body></html>"""


def expense_report_fixture() -> str:
    style = "\n".join(
        (ROOT / file).read_text(encoding="utf-8")
        for file in (
            "public/assets/print-engine.css",
            "public/assets/expenses.css",
        )
    )
    rows = "".join(
        f"<tr><td>۱۴۰۵/۰۹/{i:02}</td><td>هزینه آزمایشی {i}</td><td>۱۲٬۳۴۵</td></tr>"
        for i in range(1, 76)
    )
    return f"""<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <style>{style}</style></head><body>
    <div class="main-wrap"><aside class="sidebar">ناوبری</aside><header class="topbar">سامانه</header>
    <main class="content">
      <section class="card expense-list-workspace"><h1>هزینه‌ها</h1>
        <div class="expense-list-actions" role="group" aria-label="عملیات فهرست هزینه‌ها">
          <a class="expense-action-report" href="#">گزارش‌های تخصصی هزینه‌ها</a>
          <a class="expense-edit-link expense-action-link" href="#">خروجی اکسل</a>
          <a class="expense-edit-link expense-action-link" href="#">چاپ گزارش</a>
          <a class="expense-action-clear" href="#">پاک کردن فیلترها</a>
        </div></section>
      <section class="card expense-report-workspace"><h1>گزارش‌های تخصصی هزینه‌ها</h1>
        <form><label>نوع گزارش<select><option>ماهانه</option></select></label>
          <button>نمایش گزارش</button></form></section>
      <section class="card expense-report-print">
        <header class="expense-report-print-header"><div><small>شرکت آزمایشی</small>
          <h2>هزینه‌های ماهانه</h2><p>تمام شعب مجاز</p></div></header>
        <p class="expense-report-print-meta">زمان تهیه: ۱۴۰۵/۰۹/۲۴</p>
        <div class="table-wrap expense-report-results" role="region">
          <table><thead><tr><th>تاریخ</th><th>شرح</th><th>مبلغ (تومان)</th></tr></thead>
            <tbody>{rows}</tbody><tfoot><tr><th>جمع کل</th><th></th><th>۹۲۵٬۸۷۵</th></tr></tfoot>
          </table></div><nav aria-label="صفحه‌بندی گزارش هزینه"><a href="#">۱</a></nav>
      </section>
    </main></div></body></html>"""


def main() -> None:
    with sync_playwright() as playwright:
        try:
            browser = playwright.chromium.launch(headless=True,args=["--no-sandbox","--disable-dev-shm-usage"])
        except Exception as exc:
            raise RuntimeError("Install the Playwright Chromium browser with `python -m playwright install chromium` before browser UI and print QA") from exc
        page = browser.new_page(viewport={"width": 360, "height": 800}, device_scale_factor=1)
        errors: list[str] = []
        page.on("pageerror", lambda error: errors.append(str(error)))
        # A server page must retain all 20 rows; local sorting/search would
        # misleadingly operate on only this subset of the report.
        rows = ''.join(f'<tr><td>{i}</td><td>نمونه</td></tr>' for i in range(20))
        page.set_content('<div class="main-wrap"><main class="content">'
                         '<div class="table-wrap"><table data-pagination="server">'
                         '<thead><tr><th>شماره</th><th>شرح</th></tr></thead>'
                         f'<tbody>{rows}</tbody></table></div></main></div>')
        page.add_script_tag(content=(ROOT / "public/assets/table-experience.js").read_text(encoding="utf-8"))
        page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
        assert page.locator('tbody tr:visible').count() == 20
        assert page.locator('.sd-table-toolbar,.sd-table-pager,.sd-sort-button').count() == 0
        page.locator('table').evaluate("el => el.removeAttribute('data-pagination')")
        page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
        assert page.locator('tbody tr:visible').count() == 15
        page.get_by_role('button', name='بعدی', exact=True).click()
        assert page.locator('tbody tr:visible').count() == 5
        print('PASS: server pagination retains every row; ordinary tables still paginate')
        page.set_content(fixture(), wait_until="load")
        page.add_script_tag(content=(ROOT / "public/assets/app.js").read_text(encoding="utf-8"))
        page.evaluate("document.dispatchEvent(new Event('DOMContentLoaded'))")
        assert page.locator("[data-test-latin-id]").inner_text() == "CI E2E Service A", (
            "Visible digit localization corrupted Latin-alphanumeric identifiers"
        )
        page.locator("[data-service-option] input").check()
        total = page.locator("[data-service-total]")
        assert number(total.inner_text()) == 12345, "Fixed service amount missing from UI total"
        page.locator("[data-add-invoice-item]").click()
        page.locator('input[name="extra_title[]"]').fill("خدمت موردی")
        price_field = page.locator('input[name="extra_price[]"]')
        price_field.fill("۱.۵")
        assert price_field.evaluate("(el) => el.validity.customError"), (
            "A decimal money value was silently converted instead of rejected"
        )
        assert "نامعتبر" in total.inner_text(), (
            "Invoice preview silently treated an invalid decimal as a monetary amount"
        )
        price_field.fill("۱,۵")
        assert price_field.evaluate("(el) => el.validity.customError"), (
            "Malformed comma grouping was silently converted into a different amount"
        )
        assert "نامعتبر" in total.inner_text(), (
            "Malformed grouping was reflected as a different valid total"
        )
        price_field.fill("۲۵۰۰۰")
        assert not price_field.evaluate("(el) => el.validity.customError")
        assert number(total.inner_text()) == 37345, "Ad-hoc amount missing from live invoice total"
        columns = page.locator(".extra-invoice-row").evaluate(
            "(element) => getComputedStyle(element).gridTemplateColumns"
        )
        assert len(columns.split()) == 1, f"Mobile extra row is not one-column: {columns}"
        page.locator(".extra-invoice-row button").click()
        assert number(total.inner_text()) == 12345, "Deleting extra item left stale total"
        page.set_viewport_size({"width": 1280, "height": 900})
        page.locator("[data-add-invoice-item]").click()
        columns = page.locator(".extra-invoice-row").evaluate(
            "(element) => getComputedStyle(element).gridTemplateColumns"
        )
        assert len(columns.split()) == 3, f"Desktop financial row is not three-column: {columns}"

        page.locator('[data-dialog-open="smokeDialog"]').click()
        assert page.locator("#smokeDialog").evaluate("(element) => element.open"), "Modal failed to open"
        assert page.locator("#smokeDialog").get_attribute("aria-labelledby"), (
            "Modal lacks a programmatically associated accessible title"
        )
        page.locator("#smokeDialog [data-dialog-close]").click()
        assert not page.locator("#smokeDialog").evaluate("(element) => element.open"), "Modal failed to close"
        page.locator("[data-jalali-open]").click()
        assert page.locator(".jalali-dialog").evaluate("(element) => element.open"), "Jalali calendar did not open"
        assert page.locator(".jalali-dialog").get_attribute("aria-label") == "انتخاب تاریخ", (
            "Dynamic Jalali dialog lacks an accessible name"
        )
        page.locator(".jalali-dialog .calendar-day").first.click()
        assert re.fullmatch(r"\d{4}-\d{2}-\d{2}", page.locator('[name="invoice_date"]').input_value()), (
            "Calendar did not update ISO form value"
        )

        page.evaluate("""() => document.querySelector('#invoiceCreateForm')
            .dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}))""")
        assert page.locator(".invoice-submit").is_disabled(), "Invoice form was not locked after submission"
        page.evaluate("window.dispatchEvent(new Event('pageshow'))")
        assert page.locator(".invoice-submit").is_enabled(), (
            "Browser history restoration left invoice submission disabled"
        )

        page.emulate_media(media="print")
        toolbar = page.locator(".receipt-toolbar").evaluate(
            "(element) => getComputedStyle(element).display"
        )
        assert toolbar == "none", "Receipt printing must hide interactive controls"

        for paper_class, lower, upper in (
            ("receipt-thermal", 220, 239),
            ("receipt-a5", 410, 430),
            ("receipt-a4", 587, 603),
        ):
            page.locator(".receipt").evaluate(
                "(element, paper) => element.className = 'receipt card ' + paper + ' receipt-roll-72'",
                paper_class,
            )
            pdf = page.pdf(print_background=True, prefer_css_page_size=True)
            width = media_width(pdf)
            assert lower <= width <= upper, f"{paper_class} printed at unexpected width {width:.1f}pt"
            pages = len(re.findall(rb"/Type\s*/Page\b", pdf))
            assert pages >= 1, f"{paper_class} produced no printable pages"
            if paper_class == "receipt-thermal":
                assert pages >= 2, "Long thermal receipt did not paginate"
            print(f"Chrome {paper_class}: PDF page width {width:.1f}pt; {pages} page(s)")

        page.set_viewport_size({"width": 360, "height": 800})
        page.set_content(expense_report_fixture(), wait_until="load")
        page.emulate_media(media="screen")
        action_sizes = page.locator(".expense-list-actions>a").evaluate_all(
            "elements => elements.map(element => element.getBoundingClientRect().height)"
        )
        assert action_sizes and min(action_sizes) >= 44, (
            f"Expense list actions fell below 44px touch targets: {action_sizes}"
        )
        columns = page.locator(".expense-list-actions").evaluate(
            "element => getComputedStyle(element).gridTemplateColumns"
        )
        assert len(columns.split()) == 1, f"Expense actions did not stack at 360px: {columns}"
        page.set_viewport_size({"width": 390, "height": 800})
        columns = page.locator(".expense-list-actions").evaluate(
            "element => getComputedStyle(element).gridTemplateColumns"
        )
        assert len(columns.split()) == 2, f"Expense actions did not use two columns at 390px: {columns}"

        page.emulate_media(media="print")
        workspace_display = page.locator(".expense-report-workspace").evaluate(
            "element => getComputedStyle(element).display"
        )
        report_display = page.locator(".expense-report-print").evaluate(
            "element => getComputedStyle(element).display"
        )
        assert workspace_display == "none", "Interactive expense filters remained visible in print"
        assert report_display != "none", "Expense report results were hidden by the shared print rule"
        assert page.locator(".expense-report-results thead").evaluate(
            "element => getComputedStyle(element).display"
        ) == "table-header-group", "Expense report table heading will not repeat on printed pages"
        assert page.locator(".expense-report-results tfoot").evaluate(
            "element => getComputedStyle(element).display"
        ) == "table-row-group", "Expense report total would repeat on every printed page"
        report_pdf = page.pdf(print_background=True, prefer_css_page_size=True)
        report_width = media_width(report_pdf)
        assert 820 <= report_width <= 860, (
            f"Expense report did not use A4 landscape: {report_width:.1f}pt"
        )
        report_pages = len(re.findall(rb"/Type\s*/Page\b", report_pdf))
        assert report_pages >= 2, "Long expense report did not paginate"
        print(f"Chrome expense report: PDF page width {report_width:.1f}pt; {report_pages} page(s)")
        assert not errors, "Browser JavaScript errors: " + "; ".join(errors)
        browser.close()
    print("PASS: Chromium invoice amounts, invalid input, busy-state recovery, responsive forms, modal, Jalali date, print widths and pagination")


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:
        print(f"Browser UI/print audit failed: {exc}", file=sys.stderr)
        raise

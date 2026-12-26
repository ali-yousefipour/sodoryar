'use strict';

const form = document.getElementById('reviewForm');
const nameField = document.getElementById('driverName');
const codeField = document.getElementById('nationalCode');
const status = document.getElementById('status');
const openButton = document.getElementById('openInvoiceButton');

async function loadReview() {
  const review = await chrome.runtime.sendMessage({ type: 'GET_DRIVER_REVIEW' });
  if (!review) {
    status.textContent = 'در صفحه تاکسیرانی، راننده را انتخاب کنید و آیکن افزونه را بزنید؛ یا اطلاعات را دستی وارد کنید.';
    return;
  }
  nameField.value = review.fields?.driverName || '';
  codeField.value = review.fields?.nationalCode || '';
  status.textContent = review.readError || (review.fields?.nationalCode || review.fields?.driverName
    ? 'اطلاعات انتخاب‌شده آمادهٔ بازبینی است.'
    : 'کدی تشخیص داده نشد؛ کد ملی را دستی وارد کنید.');
}

loadReview().catch(() => { status.textContent = 'خواندن اطلاعات موقت افزونه ناموفق بود.'; });
chrome.storage.onChanged.addListener((changes, area) => {
  if (area === 'session' && changes['pending-driver-review']) {
    loadReview().catch(() => { status.textContent = 'خواندن اطلاعات موقت افزونه ناموفق بود.'; });
  }
});

form.addEventListener('input', () => { status.textContent = 'اطلاعات ویرایش شد؛ کد ملی را پیش از ادامه بررسی کنید.'; });

document.getElementById('clearButton').addEventListener('click', async () => {
  form.reset();
  await chrome.runtime.sendMessage({ type: 'CLEAR_DRIVER_REVIEW' });
  status.textContent = 'اطلاعات پنل پاک شد.';
  codeField.focus();
});

openButton.addEventListener('click', async () => {
  const nationalCode = SodoryarSourceParser.asciiDigits(codeField.value).trim();
  if (!SodoryarSourceParser.validIranianNationalCode(nationalCode)) {
    status.textContent = 'کد ملی ده‌رقمی معتبر وارد کنید.';
    codeField.focus();
    return;
  }
  const fields = { nationalCode, driverName: nameField.value.trim().slice(0, 180) };
  openButton.disabled = true;
  form.setAttribute('aria-busy', 'true');
  status.textContent = 'در حال بازکردن صدوریار…';
  try {
    const result = await chrome.runtime.sendMessage({ type: 'OPEN_INVOICE_TAB', fields });
    if (!result?.opened) {
      status.textContent = result?.error || 'بازکردن صدوریار ناموفق بود.';
      return;
    }
    form.reset();
    status.textContent = 'تب صدوریار باز شد. اگر ورود لازم است، در فرم اصلی وارد شوید؛ ویزارد فاکتور پس از ورود باز می‌شود.';
  } catch {
    status.textContent = 'ارتباط با افزونه قطع شد. دوباره تلاش کنید.';
  } finally {
    openButton.disabled = false;
    form.removeAttribute('aria-busy');
  }
});

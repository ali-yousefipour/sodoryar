# ممیزی تصویری صدوریار

این ابزار فقط صفحات را باز می‌کند و از آنها و مودال‌های استاندارد اسکرین‌شات می‌گیرد؛ **هیچ فرم مالی را ارسال نمی‌کند**. اجرا باید از دستگاه تست با دسترسی مجاز و حساب آزمایشی انجام شود. داده‌های واقعی مشتریان ممکن است در تصاویر ذخیره شوند؛ فایل‌ها را محرمانه نگه دارید و منتشر نکنید.

## پیش‌نیاز

- Node.js 20+ و Playwright
- مرورگرهای Playwright نصب‌شده
- فایل `storageState` تولیدشده از ورود مجاز در یک نشست آزمایشی، خارج از مخزن

```bash
npm install --no-save playwright
npx playwright install chromium firefox webkit
SODORYAR_STORAGE_STATE=/secure/auth.json node scripts/visual-audit.mjs
```

برای کاهش بار سایت عملیاتی، ابتدا محدوده را محدود کنید:

```bash
SODORYAR_STORAGE_STATE=/secure/auth.json \
SODORYAR_AUDIT_PAGES=invoices,invoice_manager,users \
SODORYAR_AUDIT_BROWSERS=chromium \
SODORYAR_AUDIT_WIDTHS=390,1440 \
SODORYAR_AUDIT_DELAY_MS=500 \
node scripts/visual-audit.mjs
```

پارامتر اختیاری `SODORYAR_BASE_URL` نشانی محیط آزمایش و `SODORYAR_AUDIT_OUT` پوشه محلی نتایج را تعیین می‌کند. خروجی پیش‌فرض `visual-audit-output/` است و همراه با فایل `auth.json` در `.gitignore` قرار گرفته است.

## تفسیر خروجی

- `captured` و `dialog-captured`: تصویر گرفته شد؛ به معنای تأیید طراحی توسط انسان نیست.
- `page-overflow` و `dialog-overflow`: سرریز افقی که به بررسی و اصلاح نیاز دارد.
- `unlabeled-dialogs` و `dialog-missing-label`: نیازمند بررسی نام قابل دسترس مودال.
- `sidebar-multiple-groups-open`: احتمال نقض رفتار تک‌آکاردئونی منو.
- `blocked-login`: نشست منقضی یا نامعتبر؛ صفحه تست نشده است.
- `http-error` و `navigation-error`: پاسخ ناموفق یا خطای بارگذاری.
- `javascript-error`: خطای اسکریپت در صفحه.
- `dialog-error`: بازشدن مودال به دلیل مشکل تعامل یا محدودیت دسترسی موفق نشد.

فایل `findings.json` و تصاویر صرفاً شواهد کمکی هستند. برای پذیرش نهایی باید پوشش نقش‌های مختلف، بازبینی تصویری و تست کیبورد و تعامل دستی نیز انجام شود. تست بدون حساب احراز هویت معتبر به‌هیچ‌وجه نباید «موفق» تلقی شود.

## موارد پایان‌نیافته

برای تمام صفحات و نقش‌ها، عکس موبایل و دسکتاپ در سه موتور مرورگر مرور شود؛ ویزاردها در مراحل مختلف، خطاهای فرم، صفحه‌های خالی و در حال بارگذاری نیز بررسی شوند. هر یافته با اولویت، مسیر، مرورگر، اندازه صفحه و شواهد قبل/بعد در Issue #28 ثبت شود.

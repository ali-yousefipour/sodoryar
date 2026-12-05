# توسعه و کنترل کیفیت صدوریار

## نسخه‌ها و منابع معتبر

`composer.json` مرجع PHP **8.4.x** و افزونه‌های `gd`, `mbstring`, `pdo_mysql`, `zip` است؛ `composer.lock` مرجع وابستگی PDF است. توضیح قدیمی PHP 8.2 در README معیار نصب نیست. CI پایگاه داده در `.github/workflows/deploy-shared-host.yml` از **MariaDB 11.4** استفاده می‌کند. مرورگر فایل‌های JavaScript ساده را بدون build مصرف می‌کند. Node 22 و Python 3.12+ فقط ابزار توسعه‌اند.

GitHub MCP از اتصال موجود استفاده می‌کند؛ اتصال یا پلاگین دوم لازم نیست. `rg` ابزار جستجوی پیش‌فرض است. تنظیم محلی `.codex/config.toml` فقط MCP بلااستفادهٔ `node_repl` را برای این پروژه غیرفعال می‌کند؛ برای کار نیازمند آن، همان تنظیم را فعال کنید. تنظیمات عمومی پروژه‌های دیگر تغییر نمی‌کنند. مهارت‌های اختصاصی در `.agents/skills` قرار دارند و فقط مهارت مرتبط باید بارگذاری شود.

## نصب ابزارها

```sh
composer install --no-interaction --no-scripts
composer install --working-dir=tools/quality --no-interaction --no-scripts
npm ci --ignore-scripts
python -m venv .venv-quality
# Linux/macOS: source .venv-quality/bin/activate
# PowerShell: .venv-quality/Scripts/Activate.ps1
python -m pip install -r tools/quality/requirements.txt
```

ابزارهای PHP توسعه در `tools/quality/vendor` هستند و وارد `vendor` عملیاتی نمی‌شوند. lockfile هر دو مجموعه باید ثبت شود. در PowerShell بدون فعال‌سازی venv، متغیر `SODORYAR_PYTHON` را برابر مسیر کامل Python همان محیط قرار دهید. PHP و Node باید در PATH باشند. نصب ripgrep روی محیط فاقد آن: بستهٔ رسمی سیستم‌عامل یا `winget install BurntSushi.ripgrep.MSVC`؛ نصب تکراری لازم نیست.

## دستورهای اجرایی

| دستور | پوشش |
| --- | --- |
| `php scripts/check-php` | بررسی syntax همهٔ PHPهای برنامه، تست و اسکریپت؛ اجرای bootstrap ندارد |
| `php scripts/test-payments` | نقدی، POS، ترکیبی، جزئی، ابطال، استفاده مجدد مرجع، idempotency و کنترل‌های هزینه |
| `php scripts/test-invoice-flow` | مبلغ، ثبت/ویرایش، شماره، تاریخ، دسترسی تاریخچه و قراردادهای چاپ |
| `php scripts/test-branch-permissions` | شعب مجاز/غیرمجاز، بانک رانندگان، tenant، مالک سند، مجوز، CSRF و ابطال نشست |
| `php scripts/check-deployment-scope` | مقصد و ترتیب کنترل مالکیت، payload، عدم حذف FTP و قراردادهای موجود انتشار |
| `php scripts/check-quality` | syntax PHP/JS، تمام تست‌های مستقل PHP، PHPStan، formatter، ESLint، Prettier، SQLFluff و اعتبارسنجی مهارت‌ها و ابزارها |

فایل‌های بدون پسوند عمداً با `php` اجرا می‌شوند تا PowerShell و Linux یک دستور داشته باشند؛ روی Linux با مجوز اجرا نیز قابل اجرا هستند. هر تست در پردازش جدا اجرا می‌شود. هیچ دستور بالا به FTP وصل نمی‌شود یا پایگاه داده را تغییر نمی‌دهد. گزارش کامل در `.quality-reports/` ذخیره می‌شود؛ ابتدا خلاصه، سپس فقط انتهای گزارش ناموفق را بخوانید. گزارش‌ها ignored هستند و نباید حاوی دادهٔ عملیاتی ثبت‌شده در Git شوند.

## تحلیل، قالب‌بندی و امنیت

- PHPStan کل `src/` و router را بدون اجرای برنامه تحلیل می‌کند. سطح شروع 1 است. baseline اولیه فقط ۸ هشدار پیشین `variable.undefined` را ثبت می‌کند: ۷ مورد `$reportFilter` در router و ۱ مورد `$newShift` در پرداخت. شمار و مسیر دقیق محدود است؛ کد runtime برای خاموش‌کردن این هشدارها تغییر نکرده است. این هشدارها نیازمند بررسی جداگانه‌اند و نتیجهٔ سبز به معنی پاک‌بودن کل کد قدیمی نیست. baseline جدید را برای سبزکردن تغییرات جدید تولید نکنید.
- PHP-CS-Fixer در حالت dry-run، با PSR-12 و بدون risky rules روی PHP ابزارهای توسعهٔ جدید اجرا می‌شود. کد مالی موجود بازقالب‌بندی نمی‌شود؛ syntax و PHPStan آن را پوشش می‌دهند. گسترش محدودهٔ formatter باید تغییر جداگانه با diff قابل بررسی باشد.
- ESLint خطاهای قطعی JS را روی تمام assetها می‌گیرد؛ Prettier فعلاً فایل‌های تنظیمات توسعهٔ جدید را کنترل می‌کند. برای تغییر UI، تست Chromium موجود را نیز اجرا کنید؛ قالب‌بندی، آزمون بصری نیست.
- SQLFluff با dialect MySQL، parse و قاعدهٔ ممنوعیت `DROP DATABASE`/`TRUNCATE TABLE` را روی SQLهای مخزن بررسی می‌کند. پشتیبانی parser جای اجرای واقعی migration در MariaDB نیست؛ استثنای parser باید دقیق و مستند باشد.
- ممیزی وابستگی‌ها: `composer audit --locked`، `composer audit --locked --working-dir=tools/quality` و `npm audit --audit-level=high`. CI هر سه را اجرا می‌کند.
- job امنیت CI از Semgrep pin‌شده و قواعد محلی `.semgrep.yml` با metrics خاموش استفاده می‌کند. نمونه‌های امن/ناامن در `tools/quality/fixtures/security.php` هستند؛ فایل fixture را اجرا نکنید. قواعد مسیر ورودی درخواست به SQL و اجرای فرمان/کد را بررسی می‌کنند؛ تحلیل بین‌رویه‌ای کامل یا اثبات نبود XSS/CSRF نیستند. تست‌های دسترسی/نشست/CSP مکمل‌اند.
- Gate امنیت با `scripts/security-gate.py` اجرا می‌شود. ۶ هشدار قدیمی بررسی‌شده در `tools/quality/security-baseline.json` با دلیل، شماره خط و SHA-256 کل فایل پس از یکسان‌سازی CRLF/LF محدود شده‌اند: روش پرداخت allowlist‌شده، placeholder ثابت، کلیدهای ثابت اطلاعات شعبه و بخش SQL از خروجی جفت SQL/پارامتر. مقادیر ورودی همچنان bind می‌شوند. هشدار جدید یا تغییر محتوای فایل مربوط، استثنا را نامعتبر می‌کند و بازبینی مجدد لازم است؛ کل فایل یا rule از اسکن حذف نشده است. گزارش خام همهٔ هشدارها ذخیره می‌شود.

## تست پایگاه داده، مرورگر و محیط عملیاتی

تست‌رانر مستقل PHP حفظ شده است؛ PHPUnit تکراری اضافه نمی‌شود. تست‌های offline شامل آزمون تابع و قرارداد سورس هستند و جای تست اتمیک واقعی، رقابت هم‌زمان یا مرورگر را نمی‌گیرند.

CI موجود MariaDB disposable با نام دقیق `sodoryar_integration_test` و host محلی ایجاد می‌کند؛ `integration/expense-ledger-smoke.php`، بازیابی backup و E2E مالی/هزینه در همان محیط اجرا می‌شوند. guardهای `SODORYAR_INTEGRATION=1`، DB_HOST و DB_NAME را حذف نکنید. دستور `bash scripts/validate-release.sh` نیز gate قدیمی release را حفظ می‌کند. روی Windows برای این بخش از CI Linux یا محیط ایزولهٔ سازگار استفاده کنید؛ از credential عملیاتی استفاده نکنید.

چاپ/واکنش‌گرایی: `python -m pip install playwright==1.56.0` و `python scripts/browser-ui-print-smoke.py`. برای عملیات واقعی مالی از E2E موجود فقط روی fixture ایزوله استفاده کنید. Smoke عملیاتی فقط خواندنی است: `python scripts/smoke-production.py`؛ صفحهٔ ورود، CSP، شناسهٔ انتشار و خصوصی‌بودن مسیرها را کنترل می‌کند و سند/پرداخت ایجاد نمی‌کند.

## سیاست انتشار

تغییرات فقط در مهارت‌ها، تست، اسکریپت، مستندات و ابزارهای توسعه، job انتشار FTP را فعال نمی‌کنند. تغییر `public/`، `src/`، SQL، فایل‌های runtime Composer و مسیر ناشناخته نیازمند انتشار است. `workflow_dispatch` همچنان درخواست صریح انتشار است. دسته‌بندی با `scripts/deployment-scope.py` و آزمون رفتاری `tests/development-tools.py` کنترل می‌شود؛ مسیر جدید را بدون بررسی payload به فهرست توسعه اضافه نکنید.

Gateهای source-validation و database-integration و کنترل مالکیت مقصد باقی می‌مانند. دستور انتشار دستی برای بررسی ابزار توسعه لازم نیست. سیاست بازیابی و اصلاحیه مالی در `FINANCE_RELEASE_AND_RECOVERY_1405.md` مرجع است. هیچ secret جدیدی در مخزن یا گزارش ابزار ثبت نکنید.

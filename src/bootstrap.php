<?php
declare(strict_types=1);

function sodoryar_app_root(): string {
    return defined('SODORYAR_APP_ROOT') ? (string)SODORYAR_APP_ROOT : dirname(__DIR__);
}

function config(string $key, string $default = ''): string {
    static $values = null;
    if ($values === null) {
        $values = [];
        $path = sodoryar_app_root() . '/.env';
        if (is_readable($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
                [$k, $v] = explode('=', $line, 2);
                $values[trim($k)] = trim($v, " \t\r\n\"'");
            }
        }
    }
    // An environment variable set to '0' or '' must not silently fall back to .env.
    $environmentValue = getenv($key);
    return $environmentValue !== false ? (string)$environmentValue : (string)($values[$key] ?? $default);
}

require_once __DIR__ . '/auth.php';

ini_set('display_errors', config('APP_ENV', 'production') === 'development' ? '1' : '0');
date_default_timezone_set('Asia/Tehran');
if (!auth_is_extension_request()) {
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
// Shared hosts sometimes configure an unavailable or non-persistent global
// PHP session directory. Keep production sessions in the protected application
// directory when it is writable, never inside the public document root.
if (PHP_SAPI !== 'cli') {
    $privateSessionDirectory = sodoryar_app_root() . '/sessions';
    if ((is_dir($privateSessionDirectory)
            || @mkdir($privateSessionDirectory, 0700, true))
        && is_writable($privateSessionDirectory)) {
        session_save_path($privateSessionDirectory);
    } else {
        error_log('Sodoryar: protected session directory unavailable; using PHP configured session storage.');
    }
}
ini_set('session.use_cookies', '1');
session_name('sodoryar_session');
session_set_cookie_params([
    'httponly' => true, 'secure' => config('SESSION_SECURE', '1') === '1',
    'samesite' => 'Lax', 'path' => '/',
]);
if (!@session_start() || session_status() !== PHP_SESSION_ACTIVE) {
    error_log('Sodoryar: PHP session storage unavailable; login requests cannot be validated.');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('سرویس نشست موقتاً در دسترس نیست؛ لطفاً با پشتیبانی تماس بگیرید.');
}
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: SAMEORIGIN');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
header('Cache-Control: private, no-store');
header('Content-Security-Policy: default-src \'self\'; script-src \'self\'; style-src \'self\' https://fonts.googleapis.com; font-src \'self\' https://fonts.gstatic.com; img-src \'self\' data: blob:; object-src \'none\'; base-uri \'self\'; form-action \'self\'; frame-ancestors \'self\'');
if (config('SESSION_SECURE', '1') === '1') header('Strict-Transport-Security: max-age=31536000');

function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            config('DB_HOST', 'localhost'), config('DB_PORT', '3306'), config('DB_NAME'));
        $pdo = new PDO($dsn, config('DB_USER'), config('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+03:30'");
    }
    return $pdo;
}
function query(string $sql, array $params = []): PDOStatement {
    $stmt = db()->prepare($sql); $stmt->execute($params); return $stmt;
}
function login_attempt_key(string $username): string {
    return hash('sha256', strtolower(trim($username)) . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}
function login_ip_key(): string {
    return hash('sha256','ip:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}
function login_is_limited(string $key,int $limit=5): bool {
    return (int) query('SELECT COUNT(*) FROM login_attempts WHERE attempt_key=? AND created_at >= NOW() - INTERVAL 15 MINUTE',[$key])->fetchColumn() >= $limit;
}
function login_failed(string $key): void {
    query('INSERT INTO login_attempts(attempt_key) VALUES(?)',[$key]);
}
function login_succeeded(string $key): void {
    query('DELETE FROM login_attempts WHERE attempt_key=?',[$key]);
}
function login_captcha_new(): array {
    $a=random_int(2,9); $b=random_int(2,9);
    $_SESSION['login_captcha']=['answer'=>(string)($a+$b),'issued_at'=>time()];
    return [$a,$b];
}
function login_captcha_verify(string $submitted): bool {
    $challenge=$_SESSION['login_captcha']??null;
    unset($_SESSION['login_captcha']);
    $value=ascii_digits(trim($submitted));
    return is_array($challenge) && isset($challenge['answer'],$challenge['issued_at'])
        && time()-(int)$challenge['issued_at']<=300 && time()>=(int)$challenge['issued_at']
        && preg_match('/^[0-9]{1,2}$/D',$value)===1 && hash_equals((string)$challenge['answer'],$value);
}
/** Keep database/driver errors out of the HTML response. */
function public_operation_error(Throwable $ex): string {
    if ($ex instanceof PDOException) {
        return 'عملیات به دلیل خطای داخلی انجام نشد. لطفاً بعداً دوباره تلاش کنید.';
    }
    if ($ex instanceof RuntimeException) return $ex->getMessage();
    return 'عملیات به دلیل خطای داخلی انجام نشد. لطفاً بعداً دوباره تلاش کنید.';
}

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function fa_digits(string|int|float $value): string {
    return strtr((string)$value,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}
function ascii_digits(string $value): string {
    return strtr($value,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
}
/** Format integer totals without floating point or PHP_INT_MAX truncation. */
function money(int|string $amount): string {
    $digits=trim((string)$amount);
    if (!preg_match('/^-?[0-9]+$/D',$digits)) {
        throw new InvalidArgumentException('Monetary display value must be an integer.');
    }
    $negative=str_starts_with($digits,'-');
    if ($negative) $digits=substr($digits,1);
    $digits=ltrim($digits,'0');
    if ($digits==='') return fa_digits('0');
    $groups=preg_replace('/\\B(?=(?:[0-9]{3})+(?![0-9]))/','٬',$digits);
    return fa_digits(($negative?'-':'').$groups);
}
function user(): ?array { return auth_is_extension_request() ? AuthRequestContext::extensionActor() : ($_SESSION['user'] ?? null); }
function is_super(): bool { return (user()['role'] ?? '') === 'superadmin'; }
/** Optional session version for revoking old sessions on credential/role changes. */
function auth_version_ready(): bool {
    static $ready=null;
    if ($ready===null) {
        $ready=(bool)query("SHOW COLUMNS FROM users LIKE 'auth_version'")->fetch();
    }
    return $ready;
}
/** Revoke stale access-bearing sessions after role, scope or permission changes.
 * Must be called inside the same transaction as the access change.
 */
function revoke_access_sessions(int $userId,int $companyId): void {
    auth_require_version_schema();
    query('UPDATE users SET auth_version=auth_version+1 WHERE id=? AND company_id=?',[$userId,$companyId]);
}

require_once __DIR__ . '/subscriptions.php';

function require_login(): array {
    if (auth_is_extension_request()) {
        $actor=AuthRequestContext::extensionActor();
        if (!$actor) { http_response_code(401); exit; }
        return $actor;
    }
    $u=user(); if(!$u){header('Location: ?page=login');exit;}
    // CLI integration fixtures do not use browser cookies.
    if(PHP_SAPI!=='cli' && auth_session_expired($_SESSION,time())) {
        $_SESSION=[];session_regenerate_id(true);rotate_csrf_token();header('Location: ?page=login');exit;
    }
    auth_require_version_schema();
    static $checked=false;
    if(!$checked){
        $record=query('SELECT u.id,u.role,u.company_id,u.full_name,u.is_active,u.auth_version,c.is_active company_active FROM users u LEFT JOIN companies c ON c.id=u.company_id WHERE u.id=?',[$u['id']])->fetch();
        if(!$record || !(int)$record['is_active'] || ($record['role']!=='superadmin' && !(int)$record['company_active'])
            || !isset($_SESSION['auth_version']) || !is_int($_SESSION['auth_version']) || $_SESSION['auth_version']<1 || $_SESSION['auth_version'] !== (int)$record['auth_version']
            || (PHP_SAPI!=='cli' && !auth_session_registered((int)$record['id'],(int)$record['auth_version']))) {
            $_SESSION=[];session_regenerate_id(true);rotate_csrf_token();header('Location: ?page=login');exit;
        }
        if($record['role']!=='superadmin')sodoryar_subscription_enforce((int)$record['company_id']);
        $_SESSION['user']=['id'=>(int)$record['id'],'role'=>$record['role'],'company_id'=>$record['company_id'],'full_name'=>$record['full_name']];
        $checked=true;
    }
    $_SESSION['last_activity']=time();
    if(time()-(int)($_SESSION['regenerated_at']??0)>900){
        if(!session_regenerate_id(true)){$_SESSION=[];header('Location: ?page=login');exit;}
        $_SESSION['regenerated_at']=time();
    }
    return $_SESSION['user'];
}
function tenant_id(): int {
    $u = require_login();
    if (is_super()) {
        $id = (int) ($_SESSION['selected_company'] ?? 0);
        if ($id < 1) throw new RuntimeException('ابتدا یک شرکت انتخاب کنید.');
        // A tenant selected earlier must not remain accessible after deactivation.
        // Never accept the selected tenant from request parameters.
        if (!query('SELECT 1 FROM companies WHERE id=? AND is_active=1 LIMIT 1', [$id])->fetchColumn()) {
            unset($_SESSION['selected_company']);
            http_response_code(403);
            throw new RuntimeException('شرکت انتخاب‌شده غیرفعال یا نامعتبر است. دوباره شرکت را انتخاب کنید.');
        }
        return $id;
    }
    return (int) $u['company_id'];
}
function require_admin(): void {
    if (!in_array(user()['role'] ?? '', ['superadmin','company_admin'], true)) {
        http_response_code(403); exit('دسترسی مجاز نیست');
    }
}
function permission_catalog(): array {
    return [
        'automation.manage_archive'=>'مدیریت بایگانی سازمانی', 'automation.manage_organization'=>'مدیریت ساختار سازمانی', 'automation.view_reports'=>'گزارش تجمیعی مکاتبات', 'automation.view'=>'مشاهده کارتابل', 'automation.create'=>'ایجاد نامه', 'automation.send_internal'=>'ارسال داخلی', 'automation.send_external'=>'ارسال بین شرکتی', 'automation.receive'=>'دریافت نامه', 'automation.refer'=>'ارجاع نامه', 'automation.approve'=>'تأیید نامه', 'automation.sign'=>'تأیید داخلی و صدور نامه', 'automation.archive'=>'بایگانی شخصی', 'automation.delete'=>'حذف شخصی', 'automation.restore'=>'بازیابی نامه', 'automation.manage_registry'=>'مدیریت دبیرخانه', 'automation.view_confidential'=>'مشاهده نامه محرمانه مجاز',
        'sms.reminders.manage'=>'مدیریت یادآوری خودکار مدارک', 'sms.send'=>'ارسال پیامک', 'sms.send_bulk'=>'ارسال گروهی پیامک', 'sms.templates.manage'=>'مدیریت قالب‌های پیامک', 'sms.schedules.manage'=>'زمان‌بندی ارسال پیامک', 'sms.reports.view'=>'گزارش پیامک شرکت',
        'sms.settings.view'=>'مشاهده تنظیمات پیامک', 'sms.settings.manage'=>'مدیریت حساب پیامک شرکت',
        'imports.rollback'=>'بازیابی بانک مشترک (مدیر کل)', 'imports.view'=>'مشاهده مرکز ایمپورت', 'imports.execute'=>'اجرای ایمپورت بانک مشترک', 'imports.history.view'=>'مشاهده سوابق ایمپورت',
        'expenses.view'=>'مشاهده هزینه‌ها', 'expenses.create'=>'ثبت هزینه',
        'expenses.export'=>'خروجی هزینه‌ها',
        'customers.view'=>'مشاهده تاکسیرانان', 'customers.create'=>'ثبت تاکسیران',
        'services.view'=>'مشاهده خدمات', 'invoices.view'=>'مشاهده فاکتورها',
        'invoices.create'=>'صدور فاکتور', 'reports.view'=>'گزارش‌های مالی',
        'reports.export'=>'دریافت اکسل گزارش‌های مالی', 'activity.export'=>'دریافت اکسل فعالیت کاربران',
        'bills.view'=>'مشاهده قبوض', 'bills.create'=>'ثبت پرداخت قبض',
        'commissions.view'=>'مشاهده پورسانت', 'pos.view'=>'مشاهده کارتخوان‌ها',
        'activity.view'=>'مشاهده لاگ فعالیت',
        'users.manage'=>'مدیریت کاربران شرکت', 'roles.manage'=>'مدیریت نقش‌های شرکت',
        'invoices.print'=>'چاپ فاکتور', 'invoices.payment_edit'=>'ویرایش روش پرداخت فاکتور',
        'invoices.void'=>'ابطال فاکتور',
        'cashbox.view'=>'مشاهده صندوق روزانه', 'cashbox.open'=>'شروع شیفت صندوق',
        'cashbox.adjust'=>'ثبت ورود و خروج وجه صندوق', 'cashbox.close'=>'درخواست تسویه صندوق',
        'cashbox.manage'=>'مدیریت صندوق‌ها', 'cashbox.approve'=>'تأیید تسویه صندوق',
        'periods.manage'=>'بستن و قفل دوره‌های مالی',
        'finance.reconcile'=>'ثبت بررسی و رفع مغایرت مالی',
        'bills.soft_delete'=>'انتقال فیش به سطل زباله',
        'bills.restore'=>'بازیابی فیش حذف‌شده',
        'bills.permanent_delete'=>'حذف دائمی فیش مجاز',
    ];
}
/** Optional IAM schema; retain the legacy permission system until migration 010. */
/** Consistent, localized permission groups used by company IAM screens. */
function document_scopes_ready(): bool {
    static $ready=null;
    if ($ready===null) $ready=(bool)query("SHOW TABLES LIKE 'user_document_scopes'")->fetchColumn();
    return $ready;
}
/** Financial document scope. No new restrictions until migration 011 is installed. */
function document_scope(): string {
    $u=require_login();
    // Operators must never gain company-wide financial document visibility.
    // Branch membership is an additional restriction, not an ownership override.
    return $u['role']==='operator' ? 'own' : 'company';
}
function require_document_owner(int $ownerId): void {
    if (document_scope()==='own' && $ownerId!==(int)user()['id']) {
        http_response_code(403);
        if (($_SERVER['REQUEST_METHOD']??'GET')==='GET') exit('این سند خارج از محدوده دسترسی شماست.');
        throw new RuntimeException('این سند خارج از محدوده دسترسی شماست.');
    }
}
/** Permissions only for company managers; never delegate these to operators. */
function operator_permission_assignable(string $permission): bool {
    return array_key_exists($permission,permission_catalog())
        && !in_array($permission,['users.manage','roles.manage','cashbox.manage','cashbox.approve','periods.manage','finance.reconcile','sms.settings.manage','automation.manage_registry','automation.manage_organization','automation.manage_archive','imports.rollback'],true);
}
function permission_groups(): array {
    $names=[
        'customers'=>'تاکسیرانان', 'services'=>'خدمات', 'invoices'=>'فاکتورها',
        'bills'=>'فیش‌ها و قبوض', 'reports'=>'گزارش‌های مالی', 'activity'=>'گزارش فعالیت‌ها',
        'commissions'=>'پورسانت', 'pos'=>'کارتخوان‌ها', 'cashbox'=>'صندوق و تسویه', 'periods'=>'دوره مالی', 'users'=>'کاربران',
        'roles'=>'مدیریت نقش‌ها', 'expenses'=>'هزینه‌ها', 'imports'=>'ورود اطلاعات', 'sms'=>'پیامک', 'automation'=>'اتوماسیون اداری'
    ];
    $groups=[];
    foreach(permission_catalog() as $key=>$label) {
        $module=explode('.',$key,2)[0];
        $group=$names[$module]??$module;
        $groups[$group][$key]=$label;
    }
    return $groups;
}
function company_roles_ready(): bool {
    static $ready=null;
    if ($ready===null) {
        try {
            $ready=(bool)query("SHOW TABLES LIKE 'company_roles'")->fetchColumn()
                && (bool)query("SHOW TABLES LIKE 'company_role_permissions'")->fetchColumn()
                && (bool)query("SHOW TABLES LIKE 'user_role_assignments'")->fetchColumn()
                && (bool)query("SHOW COLUMNS FROM company_roles LIKE 'is_default'")->fetch();
        } catch (PDOException $ex) {
            error_log('Sodoryar IAM migration readiness: '.$ex->getCode());
            $ready=false;
        }
    }
    return $ready;
}
function effective_operator_permissions(int $userId, int $companyId): array {
    $direct=query('SELECT permission_key FROM user_permissions WHERE user_id=?',[$userId])->fetchAll(PDO::FETCH_COLUMN);
    $direct=array_values(array_filter($direct,'operator_permission_assignable'));
    if (!company_roles_ready()) return $direct;
    $inherited=query('SELECT rp.permission_key
        FROM user_role_assignments a
        JOIN company_roles r ON r.id=a.role_id AND r.company_id=a.company_id AND r.is_active=1
        JOIN company_role_permissions rp ON rp.role_id=r.id AND rp.company_id=r.company_id
        WHERE a.user_id=? AND a.company_id=?',[$userId,$companyId])->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_unique(array_filter(array_merge($direct,$inherited),'operator_permission_assignable')));
}
function can(string $permission): bool {
    $u = require_login();
    if (!array_key_exists($permission,permission_catalog())) return false;
    if (in_array($u['role'],['superadmin','company_admin'],true)) return true;
    static $allowed = null;
    if ($allowed === null) $allowed = effective_operator_permissions((int)$u['id'],(int)$u['company_id']);
    return in_array($permission,$allowed,true);
}
function require_permission(string $permission): void {
    if (!can($permission)) { http_response_code(403); exit('دسترسی مجاز نیست'); }
}
/** Rotate CSRF when identity or effective tenant changes to invalidate old forms. */
function rotate_csrf_token(): void { $_SESSION['csrf']=bin2hex(random_bytes(32)); }
function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function verify_csrf(): void {
    $submitted=(string)($_POST['csrf']??'');
    $previousTokenPresent=isset($_SESSION['csrf']);
    if (!hash_equals(csrf_token(), $submitted)) {
        // Never log the token or the session ID. This identifies missing
        // cookies and lost session state without exposing credentials.
        error_log('Sodoryar CSRF mismatch: cookie='.(isset($_COOKIE[session_name()])?'present':'missing')
            .' session_token='.($previousTokenPresent?'present':'missing')
            .' submitted_token='.($submitted!==''?'present':'missing'));
        http_response_code(419);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>نشست منقضی شد | صدوریار</title></head><body>'
            .'<main style="font-family:Tahoma,sans-serif;max-width:34rem;margin:12vh auto;padding:2rem;line-height:2">'
            .'<h1>نشست شما منقضی شده است</h1>'
            .'<p>برای حفاظت از حساب کاربری، لطفاً صفحه ورود را دوباره باز کنید و فرم جدید را ارسال کنید.</p>'
            .'<a href="?page=login">بازگشت به صفحه ورود</a></main></body></html>';
        exit;
    }
}
function redirect(string $page, string $message = ''): never {
    if ($message !== '') $_SESSION['flash'] = $message;
    header('Location: ?page=' . rawurlencode($page)); exit;
}
function audit(string $action, string $details = '', ?int $company = null): void {
    query('INSERT INTO activity_logs(company_id,user_id,action,details) VALUES(?,?,?,?)',
        [$company ?? (is_super() ? ($_SESSION['selected_company'] ?? null) : (user()['company_id'] ?? null)), user()['id'] ?? null, $action, $details]);
}


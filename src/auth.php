<?php
declare(strict_types=1);

/** Request-local API identity. Never persist an extension actor in the web session. */
final class AuthRequestContext {
    private static ?array $extensionActor=null;
    public static function setExtensionActor(array $row): void {
        if ((int)($row['id']??0)<1 || (int)($row['company_id']??0)<1 || (int)($row['auth_version']??0)<1 || ($row['role']??'')==='superadmin')
            throw new RuntimeException('هویت افزونه نامعتبر است.');
        self::$extensionActor=['id'=>(int)$row['id'],'company_id'=>(int)$row['company_id'],'role'=>(string)$row['role'],'full_name'=>(string)$row['full_name'],'auth_version'=>(int)$row['auth_version']];
    }
    public static function extensionActor(): ?array { return self::$extensionActor; }
}
function auth_is_extension_request(): bool {
    return isset($_GET['page']) && $_GET['page']==='extension_api'
        && (string)($_GET['op']??'')!=='web_session' && PHP_SAPI!=='cli';
}
function auth_require_version_schema(): void {
    if (!auth_version_ready()) throw new RuntimeException('مهاجرت امنیت نشست ۰۱۴ لازم است.');
}
function auth_version_matches(mixed $sessionVersion,mixed $storedVersion): bool {
    return is_int($sessionVersion) && $sessionVersion>0 && $sessionVersion===(int)$storedVersion;
}
/** NFC normalization, never trim, change case or translate digits in passwords. */
function auth_password_normalize(string $value): string {
    if (strlen($value)>4096 || str_contains($value,"\0") || !mb_check_encoding($value,'UTF-8'))
        throw new RuntimeException('رمز عبور ورودی معتبر نیست.');
    if (class_exists('Normalizer')) {
        $normalized=Normalizer::normalize($value,Normalizer::FORM_C);
        if ($normalized===false) throw new RuntimeException('رمز عبور ورودی معتبر نیست.');
        return $normalized;
    }
    // Existing credentials remain verifiable without intl; reject creation of
    // Unicode passwords rather than silently use a different normalization policy.
    if (preg_match('/[^\x00-\x7f]/',$value)) throw new RuntimeException('برای رمزهای یونیکد، افزونه intl روی PHP لازم است.');
    return $value;
}
function auth_password_policy(string $value): string {
    $value=auth_password_normalize($value);
    $length=mb_strlen($value,'UTF-8');
    if($length<15 || $length>128) throw new RuntimeException('رمز عبور باید بین ۱۵ تا ۱۲۸ کاراکتر باشد.');
    return $value;
}
function auth_password_algorithm(): string|int {
    return defined('PASSWORD_ARGON2ID') && in_array(PASSWORD_ARGON2ID,password_algos(),true) ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
}
function auth_password_options(): array {
    return auth_password_algorithm()===PASSWORD_BCRYPT ? ['cost'=>12] : ['memory_cost'=>19456,'time_cost'=>2];
}
function auth_password_hash(string $value,?string $confirmation=null): string {
    $value=auth_password_policy($value);
    if($confirmation!==null && !hash_equals($value,auth_password_normalize($confirmation)))
        throw new RuntimeException('تکرار رمز عبور مطابقت ندارد.');
    return auth_hash_normalized($value);
}
const AUTH_BCRYPT_PREFIX='sdy-bcrypt-sha384-v1:';
function auth_bcrypt_material(string $password): string {
    return base64_encode(hash('sha384',"sodoryar-password-v1\0".$password,true));
}
function auth_hash_normalized(string $value): string {
    // A versioned, domain-separated prehash prevents bcrypt's 72-byte truncation
    // while preserving the full Unicode password. Legacy bcrypt remains readable.
    if(auth_password_algorithm()===PASSWORD_BCRYPT)
        return AUTH_BCRYPT_PREFIX.password_hash(auth_bcrypt_material($value),PASSWORD_BCRYPT,auth_password_options());
    return password_hash($value,auth_password_algorithm(),auth_password_options());
}
/** Verify raw legacy credentials first, including existing bcrypt hashes. */
function auth_password_verify(string $password,string $hash): bool {
    if(strlen($password)>4096 || str_contains($password,"\0")) return false;
    if(str_starts_with($hash,AUTH_BCRYPT_PREFIX)) {
        try {$normalized=auth_password_normalize($password);}catch(RuntimeException){return false;}
        return password_verify(auth_bcrypt_material($normalized),substr($hash,strlen(AUTH_BCRYPT_PREFIX)));
    }
    if(password_verify($password,$hash)) return true;
    try {$normalized=auth_password_normalize($password);} catch(RuntimeException) {return false;}
    return $normalized!==$password && password_verify($normalized,$hash);
}
/** Only rehash verified unambiguous credentials; never modify a bcrypt-truncated secret. */
function auth_password_upgrade(int $id,int $version,string $password,string $hash): void {
    $wrapped=str_starts_with($hash,AUTH_BCRYPT_PREFIX);$inner=$wrapped?substr($hash,strlen(AUTH_BCRYPT_PREFIX)):$hash;
    $info=password_get_info($inner);
    if (!$wrapped && ($info['algoName']??'')==='bcrypt' && strlen($password)>72) return;
    if (($info['algoName']??'')==='argon2id' && auth_password_algorithm()===PASSWORD_BCRYPT) return;
    if(!password_needs_rehash($inner,auth_password_algorithm(),auth_password_options()) && ($wrapped || auth_password_algorithm()!==PASSWORD_BCRYPT)) return;
    try {$normalized=auth_password_normalize($password);} catch(RuntimeException) {return;}
    // Existing short passwords are not invalidated by the new-account policy.
    $newHash=auth_hash_normalized($normalized);
    query('UPDATE users SET password_hash=? WHERE id=? AND auth_version=? AND password_hash=?',[$newHash,$id,$version,$hash]);
}
/** Atomically reserve sliding-window attempts with ordered MySQL advisory locks.
 * Reservations are retained for failures; only the exact successful attempt is removed.
 * No password, plaintext username or IP is stored here.
 */
function auth_rate_reserve(string $operation,string $account,int $accountLimit=5,int $ipLimit=20): ?array {
    if(db()->inTransaction()) throw new LogicException('Rate limit must be reserved before a mutation transaction.');
    $account=strtolower(trim($account));
    $keys=[
        hash('sha256','auth:'.$operation.':account:'.$account)=>$accountLimit,
        hash('sha256','auth:'.$operation.':ip:'.($_SERVER['REMOTE_ADDR']??'unknown'))=>$ipLimit,
    ];
    ksort($keys);$locked=[];$ids=[];
    try {
        foreach($keys as $key=>$limit) {
            if((int)query('SELECT GET_LOCK(?,5)',[$key])->fetchColumn()!==1)
                throw new RuntimeException('بررسی امنیتی موقتاً در دسترس نیست.');
            $locked[]=$key;
        }
        foreach($keys as $key=>$limit) {
            if((int)query('SELECT COUNT(*) FROM login_attempts WHERE attempt_key=? AND created_at>=NOW()-INTERVAL 15 MINUTE',[$key])->fetchColumn()>=$limit) return null;
        }
        db()->beginTransaction();
        try {
            foreach($keys as $key=>$limit) {
                query('DELETE FROM login_attempts WHERE attempt_key=? AND created_at<NOW()-INTERVAL 1 DAY',[$key]);
                query('INSERT INTO login_attempts(attempt_key) VALUES(?)',[$key]);$ids[]=(int)db()->lastInsertId();
            }
            db()->commit();
        } catch(Throwable $ex) { if(db()->inTransaction())db()->rollBack();throw $ex; }
        return $ids;
    } finally { foreach(array_reverse($locked) as $key)query('SELECT RELEASE_LOCK(?)',[$key])->fetchColumn(); }
}
function auth_rate_require(string $operation,string $account,int $accountLimit=5,int $ipLimit=20): array {
    $attempt=auth_rate_reserve($operation,$account,$accountLimit,$ipLimit);
    if($attempt===null){http_response_code(429);throw new RuntimeException('تعداد تلاش‌های ناموفق زیاد است. ۱۵ دقیقه دیگر دوباره تلاش کنید.');}
    return $attempt;
}
function auth_rate_success(array $attempt): void {
    foreach($attempt as $id) query('DELETE FROM login_attempts WHERE id=?',[(int)$id]);
}
function auth_login_user(string $login,string $password,bool $extension=false): ?array {
    auth_require_version_schema();
    $u=query('SELECT u.id,u.full_name,u.username,u.role,u.company_id,u.is_active,u.password_hash,u.auth_version,c.is_active company_active FROM users u LEFT JOIN companies c ON c.id=u.company_id WHERE u.username=? LIMIT 1',[$login])->fetch();
    // Always perform a costly check even for nonexistent accounts.
    $dummy='$2y$12$4Umg0rCJwMswRw/l.SwHvuQV01coP0eWmGzd61QH2RvAOMANUBGC.';
    $valid=auth_password_verify($password,(string)($u['password_hash']??$dummy));
    if(!$u || !$valid || !(int)$u['is_active'] || (int)$u['auth_version']<1 || ($u['role']!=='superadmin' && !(int)$u['company_active']) || ($extension && $u['role']==='superadmin'))return null;
    if($u['role']!=='superadmin')sodoryar_subscription_enforce((int)$u['company_id']);
    auth_password_upgrade((int)$u['id'],(int)$u['auth_version'],$password,(string)$u['password_hash']);
    return $u;
}
/** Require fresh credential proof for each sensitive action, before starting its transaction. */
function auth_reauthenticate(string $password,string $operation): array {
    $actor=require_login();
    $attempt=auth_rate_require($operation,(string)$actor['id']);
    $row=query('SELECT password_hash,auth_version,is_active FROM users WHERE id=?',[$actor['id']])->fetch();
    if(!$row || !(int)$row['is_active'] || !auth_version_matches($_SESSION['auth_version']??null,$row['auth_version']) || !auth_password_verify($password,(string)$row['password_hash'])) {
        audit('auth.reauth.failed',$operation);
        throw new RuntimeException('احراز هویت مجدد ناموفق بود. رمز فعلی خود را وارد کنید.');
    }
    auth_rate_success($attempt);
    audit('auth.reauth',$operation);
    return ['id'=>(int)$actor['id'],'version'=>(int)$row['auth_version']];
}
function auth_assert_fresh_actor(array $proof): void {
    $row=query('SELECT auth_version,is_active FROM users WHERE id=? FOR UPDATE',[$proof['id']])->fetch();
    if(!$row || !(int)$row['is_active'] || !auth_version_matches($proof['version'],$row['auth_version'])) throw new RuntimeException('نشست تغییر کرده است؛ دوباره وارد شوید.');
}
/** A privileged reset never asks for or reads the target's previous password.
 * Only the authenticated administrator proves their own identity. Scope checks,
 * version invalidation and audit are performed inside the same transaction.
 */
function auth_admin_reset_password(int $tenant,int $target,string $new,string $confirmation,string $adminPassword,bool $managerOnly,bool $userArchiveReady,bool $companyArchiveReady): void {
    $actor=require_login();
    $role=$actor['role']??'';
    if(auth_is_extension_request()||!in_array($role,['company_admin','superadmin'],true)||$tenant<1||$target<1||$target===(int)$actor['id'])
        throw new RuntimeException('برای بازنشانی رمز کاربر دیگر، دسترسی مدیر لازم است. رمز خودتان را در پروفایل تغییر دهید.');
    if($managerOnly){
        if($role!=='superadmin'||isset($_SESSION['selected_company']))throw new RuntimeException('بازنشانی رمز مدیر شرکت از داشبورد مدیریت کل انجام می‌شود.');
    }elseif(tenant_id()!==$tenant){
        throw new RuntimeException('شرکت مقصد مجاز نیست.');
    }
    $proof=auth_reauthenticate($adminPassword,'admin-password-reset');
    $hash=auth_password_hash($new,$confirmation);
    db()->beginTransaction();
    try {
        auth_assert_fresh_actor($proof);
        $company=query('SELECT id,is_active'.($companyArchiveReady?',archived_at':'').' FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        if(!$company||($companyArchiveReady&&$company['archived_at']!==null)||(!$managerOnly&&!(int)$company['is_active']))
            throw new RuntimeException('شرکت مقصد معتبر یا فعال نیست.');
        $row=query('SELECT id,role'.($userArchiveReady?',archived_at':'').' FROM users WHERE id=? AND company_id=? FOR UPDATE',[$target,$tenant])->fetch();
        if(!$row||($userArchiveReady&&$row['archived_at']!==null)||!in_array($row['role'],['operator','company_admin'],true)||($managerOnly&&$row['role']!=='company_admin'))
            throw new RuntimeException('کاربر مقصد متعلق به شرکت یا محدوده مجاز نیست؛ حساب بایگانی‌شده را ابتدا بازیابی کنید.');
        query('UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=? AND company_id=?',[$hash,$target,$tenant]);
        audit('password.admin_reset',(string)$target,$tenant);
        db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
function auth_change_password(int $id,int $version,string $old,string $new,string $confirmation): int {
    $attempt=auth_rate_require('password-change',(string)$id);
    $newHash=auth_password_hash($new,$confirmation);
    db()->beginTransaction();
    try {
        $row=query('SELECT password_hash,auth_version,is_active FROM users WHERE id=? FOR UPDATE',[$id])->fetch();
        if(!$row || !(int)$row['is_active'] || !auth_version_matches($version,$row['auth_version']) || !auth_password_verify($old,(string)$row['password_hash']))
            throw new RuntimeException('رمز فعلی یا نشست معتبر نیست.');
        if(auth_password_verify($new,(string)$row['password_hash']))throw new RuntimeException('رمز جدید باید متفاوت باشد.');
        query('UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?',[$newHash,$id]);
        audit('password.change');db()->commit();
    } catch(Throwable $ex) {if(db()->inTransaction())db()->rollBack();throw $ex;}
    auth_rate_success($attempt);
    return $version+1;
}
const AUTH_IDLE_SECONDS=1800;
const AUTH_ABSOLUTE_SECONDS=28800;
function auth_session_expired(array $session,int $now): bool {
    $issued=$session['issued_at']??0;$last=$session['last_activity']??0;
    return !is_int($issued)||!is_int($last)||$issued<1||$last<$issued||$last>$now||$now-$issued>=AUTH_ABSOLUTE_SECONDS||$now-$last>=AUTH_IDLE_SECONDS;
}
/** The session registry contains an independent random handle hash, not PHP session IDs. */
function auth_session_register(int $id,int $version): void {
    $handle=bin2hex(random_bytes(32));
    query('DELETE FROM auth_web_sessions WHERE user_id=? AND (revoked_at IS NOT NULL OR expires_at<=NOW())',[$id]);
    query('INSERT INTO auth_web_sessions(session_hash,user_id,auth_version,expires_at) VALUES(?,?,?,DATE_ADD(NOW(),INTERVAL 8 HOUR))',[hash('sha256',$handle),$id,$version]);
    $_SESSION['auth_session_handle']=$handle;
}
function auth_session_hash(): string {
    $handle=$_SESSION['auth_session_handle']??'';
    return is_string($handle)&&preg_match('/^[a-f0-9]{64}$/D',$handle)?hash('sha256',$handle):'';
}
function auth_session_registered(int $id,int $version): bool {
    $hash=auth_session_hash();if($hash==='')return false;
    $row=query('SELECT 1 FROM auth_web_sessions WHERE session_hash=? AND user_id=? AND auth_version=? AND revoked_at IS NULL AND expires_at>NOW() AND last_seen_at>NOW()-INTERVAL 30 MINUTE',[$hash,$id,$version])->fetchColumn();
    if(!$row)return false;
    query('UPDATE auth_web_sessions SET last_seen_at=NOW() WHERE session_hash=? AND user_id=? AND last_seen_at<NOW()-INTERVAL 1 MINUTE',[$hash,$id]);
    return true;
}
function auth_session_rotate(int $version): void {
    $id=(int)user()['id'];
    query('UPDATE auth_web_sessions SET revoked_at=NOW() WHERE session_hash=? AND user_id=? AND revoked_at IS NULL',[auth_session_hash(),$id]);
    if(!session_regenerate_id(true))throw new RuntimeException('نشست تازه ایجاد نشد؛ دوباره وارد شوید.');
    $_SESSION['auth_version']=$version;
    $_SESSION['regenerated_at']=time();$_SESSION['issued_at']=time();$_SESSION['last_activity']=time();
    rotate_csrf_token();auth_session_register($id,$version);
}
function auth_logout_all(): void {
    $actor=require_login();$id=(int)$actor['id'];
    db()->beginTransaction();
    try {
        query('UPDATE users SET auth_version=auth_version+1 WHERE id=?',[$id]);
        query('UPDATE auth_web_sessions SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL',[$id]);
        audit('auth.logout_all');db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
    $_SESSION=[];session_regenerate_id(true);rotate_csrf_token();
}

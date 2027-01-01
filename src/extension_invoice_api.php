<?php
declare(strict_types=1);

/** Small JSON API used only by the MV3 extension. It never uses PHP session cookies. */
function extension_api_reply(array $body,int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('Pragma: no-cache');
    echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}
function extension_api_input(): array {
    static $cached=null;
    if(is_array($cached))return $cached;
    $raw=file_get_contents('php://input');
    if(!is_string($raw)||strlen($raw)>65536)throw new RuntimeException('درخواست بیش از اندازه بزرگ است.');
    $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if(!is_array($data))throw new RuntimeException('ساختار درخواست معتبر نیست.');
    $cached=$data;
    return $cached;
}
function extension_api_ip_key(): string { return login_ip_key(); }
function extension_api_challenge(): never {
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
    $ip=extension_api_ip_key();
    if(auth_rate_reserve('extension-challenge',$ip,60,60)===null)extension_api_reply(['error'=>'درخواست پرسش امنیتی زیاد است؛ بعداً تلاش کنید.'],429);
    if((int)query('SELECT COUNT(*) FROM extension_login_challenges WHERE ip_key=? AND created_at>=NOW()-INTERVAL 1 MINUTE',[$ip])->fetchColumn()>=20)
        extension_api_reply(['error'=>'درخواست پرسش امنیتی زیاد است؛ یک دقیقه دیگر تلاش کنید.'],429);
    $challenge=bin2hex(random_bytes(32));
    $failures=(int)query('SELECT COUNT(*) FROM login_attempts WHERE attempt_key=? AND created_at>=NOW()-INTERVAL 15 MINUTE',[hash('sha256','auth:login:ip:'.($_SERVER['REMOTE_ADDR']??'unknown'))])->fetchColumn();
    $difficulty=min(22,18+intdiv($failures,2));
    query('DELETE FROM extension_login_challenges WHERE expires_at<NOW() OR attempts>=5');
    query('INSERT INTO extension_login_challenges(challenge_hash,difficulty,ip_key,expires_at) VALUES(?,?,?,DATE_ADD(NOW(),INTERVAL 3 MINUTE))',
        [hash('sha256',$challenge),$difficulty,$ip]);
    extension_api_reply(['challenge'=>$challenge,'difficulty'=>$difficulty,'expiresIn'=>180]);
}
function extension_api_pow_valid(string $challenge,string $counter,int $difficulty): bool {
    if(!preg_match('/^[a-f0-9]{64}$/D',$challenge)||!preg_match('/^(0|[1-9][0-9]{0,15})$/D',$counter)||$difficulty<18||$difficulty>22)return false;
    $digest=hash('sha256',$challenge.':'.$counter);$whole=intdiv($difficulty,4);$remaining=$difficulty%4;
    if($whole>0&&substr($digest,0,$whole)!==str_repeat('0',$whole))return false;
    return $remaining===0||hexdec($digest[$whole])<(1<<(4-$remaining));
}
function extension_api_ephemeral_actor(array $row): void {
    AuthRequestContext::setExtensionActor($row);
}
function extension_api_issue_token(array $u,string $auditEvent,?array $rateAttempt=null): array {
    if(!auth_version_ready())extension_api_reply(['error'=>'مهاجرت امنیت نشست ۰۱۴ برای ورود افزونه لازم است.'],503);
    extension_api_ephemeral_actor($u);
    if(!can('invoices.create'))extension_api_reply(['error'=>'حساب شما مجوز صدور فاکتور ندارد.'],403);
    if($rateAttempt!==null)auth_rate_success($rateAttempt);
    $plain=bin2hex(random_bytes(32));$hash=hash('sha256',$plain);$authVersion=(int)$u['auth_version'];
    if((int)$u['id']<1||(int)$u['company_id']<1||$authVersion<1)extension_api_reply(['error'=>'نشست سامانه معتبر نیست.'],401);
    query('DELETE FROM extension_access_tokens WHERE expires_at<NOW() OR revoked_at IS NOT NULL');
    query('INSERT INTO extension_access_tokens(token_hash,user_id,company_id,auth_version,expires_at) VALUES(?,?,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))',[$hash,$u['id'],$u['company_id'],$authVersion]);
    audit($auditEvent);
    return ['token'=>$plain,'expiresIn'=>1800,'user'=>['name'=>$u['full_name'],'companyId'=>(int)$u['company_id'],'userId'=>(int)$u['id'],'authVersion'=>$authVersion]];
}
function extension_api_web_session(): never {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
    if(!hash_equals('https://taxiranico.ir',(string)($_SERVER['HTTP_ORIGIN']??'')))extension_api_reply(['error'=>'مبدأ درخواست مجاز نیست.'],403);
    if(!user())extension_api_reply(['error'=>'برای اتصال افزونه ابتدا وارد صدوریار شوید.'],401);
    $u=require_login();
    if(($u['role']??'')==='superadmin'||(int)($u['company_id']??0)<1)extension_api_reply(['error'=>'برای اتصال افزونه یک حساب فعال شرکت لازم است.'],403);
    $u['auth_version']=(int)($_SESSION['auth_version']??0);
    if($u['auth_version']<1||tenant_id()!==(int)$u['company_id'])extension_api_reply(['error'=>'نشست سامانه معتبر نیست؛ دوباره وارد شوید.'],401);
    extension_api_reply(extension_api_issue_token($u,'extension.login.web_session'));
}
function extension_api_login(array $input): never {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
    if(!auth_version_ready())extension_api_reply(['error'=>'مهاجرت نشست امن ۰۱۴ برای ورود افزونه لازم است.'],503);
    $login=trim((string)($input['username']??''));$password=(string)($input['password']??'');
    $challenge=(string)($input['challenge']??'');$proof=(string)($input['proof']??'');
    if($login===''||strlen($login)>100||$password===''||strlen($password)>4096||!preg_match('/^[a-f0-9]{64}$/D',$challenge)||!preg_match('/^(0|[1-9][0-9]{0,15})$/D',$proof))
        extension_api_reply(['error'=>'ورودی ورود یا بررسی امنیتی معتبر نیست.'],422);
    $attempt=auth_rate_reserve('login',$login);$ip=login_ip_key();
    if($attempt===null)extension_api_reply(['error'=>'تعداد تلاش‌های ناموفق زیاد است. ۱۵ دقیقه دیگر دوباره تلاش کنید.'],429);
    $challengeHash=hash('sha256',$challenge);
    db()->beginTransaction();
    try{
        $challengeRow=query('SELECT difficulty,ip_key FROM extension_login_challenges WHERE challenge_hash=? AND expires_at>NOW() AND attempts<5 FOR UPDATE',[$challengeHash])->fetch();
        if(!$challengeRow||!hash_equals((string)$challengeRow['ip_key'],$ip)||!extension_api_pow_valid($challenge,$proof,(int)($challengeRow['difficulty']??0))){
            if($challengeRow)query('UPDATE extension_login_challenges SET attempts=attempts+1 WHERE challenge_hash=?',[$challengeHash]);
            db()->commit();
            extension_api_reply(['error'=>'ورود ناموفق بود. اطلاعات را بررسی و چالش تازه‌ای دریافت کنید.'],401);
        }
        query('DELETE FROM extension_login_challenges WHERE challenge_hash=?',[$challengeHash]);db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
    try{$u=auth_login_user($login,$password,true);}catch(RuntimeException){extension_api_reply(['error'=>'ورود ناموفق بود. اطلاعات حساب را بررسی کنید.'],403);}
    if(!$u)extension_api_reply(['error'=>'ورود ناموفق بود. اطلاعات را بررسی و چالش تازه‌ای دریافت کنید.'],401);
    extension_api_reply(extension_api_issue_token($u,'extension.login',$attempt));
}
function extension_api_bearer(): array {
    $header=(string)($_SERVER['HTTP_AUTHORIZATION']??'');
    $plain='';
    if(preg_match('/^Bearer ([a-f0-9]{64})$/D',$header,$m))$plain=$m[1];
    else {
        try{$input=extension_api_input();}catch(Throwable){$input=[];}
        $candidate=$input['extensionToken']??'';
        if(is_string($candidate)&&preg_match('/^[a-f0-9]{64}$/D',$candidate))$plain=$candidate;
    }
    if($plain==='')extension_api_reply(['error'=>'نشست افزونه منقضی است؛ دوباره وارد شوید.'],401);
    if(!auth_version_ready())extension_api_reply(['error'=>'مهاجرت امنیت نشست لازم است.'],503);
    $versionSelect=',u.auth_version AS current_version';
    $row=query('SELECT t.token_hash,t.user_id,t.user_id AS id,t.company_id,t.auth_version,t.expires_at,u.full_name,u.role,u.is_active,u.company_id AS actual_company'.$versionSelect.',c.is_active AS company_active FROM extension_access_tokens t JOIN users u ON u.id=t.user_id AND u.company_id=t.company_id JOIN companies c ON c.id=t.company_id WHERE t.token_hash=? AND t.revoked_at IS NULL AND t.expires_at>NOW() LIMIT 1',[hash('sha256',$plain)])->fetch();
    if(!$row||!(int)$row['is_active']||!(int)$row['company_active']||(int)$row['actual_company']!==(int)$row['company_id']||((int)$row['auth_version']<1||(int)$row['auth_version']!==(int)$row['current_version'])||$row['role']==='superadmin')
        extension_api_reply(['error'=>'نشست افزونه منقضی یا لغو شده است؛ دوباره وارد شوید.'],401);
    sodoryar_subscription_enforce((int)$row['company_id']);
    extension_api_ephemeral_actor($row);
    if(tenant_id()!==(int)$row['company_id']||!can('invoices.create'))extension_api_reply(['error'=>'دسترسی صدور فاکتور مجاز نیست.'],403);
    query('UPDATE extension_access_tokens SET last_used_at=NOW() WHERE token_hash=?',[$row['token_hash']]);
    return $row;
}
function extension_api_context(): array {
    $actor=extension_api_bearer();$tenant=(int)$actor['company_id'];$uid=(int)$actor['user_id'];
    return [$tenant,$uid,(string)$actor['token_hash']];
}
function extension_api_limit_driver_lookup(string $tokenHash): void {
    query('UPDATE extension_access_tokens SET lookup_count=IF(lookup_window_at IS NULL OR lookup_window_at<NOW()-INTERVAL 1 MINUTE,1,lookup_count+1),lookup_window_at=IF(lookup_window_at IS NULL OR lookup_window_at<NOW()-INTERVAL 1 MINUTE,NOW(),lookup_window_at) WHERE token_hash=? AND revoked_at IS NULL',[$tokenHash]);
    if((int)query('SELECT lookup_count FROM extension_access_tokens WHERE token_hash=? AND revoked_at IS NULL',[$tokenHash])->fetchColumn()>60)
        extension_api_reply(['error'=>'تعداد بررسی راننده زیاد است؛ یک دقیقه دیگر تلاش کنید.'],429);
}
function extension_api_bootstrap(): never {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
    [$tenant,$actor]=extension_api_context();$date=date('Y-m-d');
    $branches=branches_ready()?branch_choices($tenant,$actor):[];
    $terminals=branches_ready()
        ?query('SELECT DISTINCT p.id,p.brand,a.branch_id FROM pos_settings p JOIN pos_branch_assignments a ON a.terminal_id=p.id AND a.company_id=p.company_id JOIN branches b ON b.id=a.branch_id AND b.company_id=a.company_id WHERE p.company_id=? AND p.is_active=1 AND b.is_active=1 AND a.effective_from<=NOW() AND (a.effective_until IS NULL OR a.effective_until>NOW()) ORDER BY p.brand,p.id',[$tenant])->fetchAll()
        :query('SELECT id,brand FROM pos_settings WHERE company_id=? AND is_active=1 ORDER BY brand,id',[$tenant])->fetchAll();
    $defaultBranchId=null;
    if(branches_ready()){
        // Operators' branch_choices already includes their active default.
        // Company managers receive all branches, so retain their user-specific
        // assignment lookup instead of confusing it with the company default.
        if(in_array(user()['role'],['company_admin','superadmin'],true)){
            $assigned=query('SELECT a.branch_id FROM user_branch_assignments a JOIN branches b ON b.id=a.branch_id AND b.company_id=a.company_id WHERE a.company_id=? AND a.user_id=? AND a.is_active=1 AND a.is_default=1 AND b.is_active=1 LIMIT 1',[$tenant,$actor])->fetchColumn();
            if($assigned!==false)$defaultBranchId=(int)$assigned;
        }else{
            foreach($branches as $branch){if(!empty($branch['is_default'])){$defaultBranchId=(int)$branch['id'];break;}}
        }
        if($defaultBranchId===null&&count($branches)===1)$defaultBranchId=(int)$branches[0]['id'];
    }
    extension_api_reply(['user'=>['name'=>user()['full_name'],'userId'=>(int)user()['id'],'companyId'=>$tenant,'authVersion'=>(int)user()['auth_version']],'branches'=>$branches,'branchRequired'=>branches_ready(),'defaultBranchId'=>$defaultBranchId,
        'canViewPrint'=>can('invoices.view')&&can('invoices.print'),'terminals'=>$terminals,'today'=>$date]);
}
function extension_api_catalog(): never {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
    [$tenant,$actor]=extension_api_context();$input=extension_api_input();$driverType=freight_driver_type($input['driverType']??'taxi',$tenant);
    if(branches_ready()){
        $services=[];
        foreach(branch_choices($tenant,$actor) as $branch){
            foreach(effective_service_rows($tenant,date('Y-m-d'),[],(int)$branch['id'],$driverType) as $row){
                $row['branch_id']=(int)$branch['id'];$services[]=$row;
            }
        }
    }else $services=effective_service_rows($tenant,date('Y-m-d'),[],null,$driverType);
    extension_api_reply(['services'=>$services]);
}
function extension_api_driver(int $tenant,string $code,string $driverType='taxi'): array {
    $code=ascii_digits(trim($code));
    if(!extension_api_valid_national_code($code))throw new RuntimeException('کد ملی ده‌رقمی معتبر وارد کنید.');
    $driver=$driverType==='freight'
        ? query("SELECT national_code,first_name,last_name FROM customers WHERE company_id=? AND driver_type='freight' AND national_code=?",[$tenant,$code])->fetch()
        : query('SELECT national_code,first_name,last_name FROM global_drivers WHERE national_code=?',[$code])->fetch();
    return $driver?:[];
}
function extension_api_valid_national_code(string $code): bool {
    if(!preg_match('/^[0-9]{10}$/D',$code)||preg_match('/^(\d)\1{9}$/D',$code))return false;
    $sum=0;for($i=0;$i<9;$i++)$sum+=(int)$code[$i]*(10-$i);
    $remainder=$sum%11;$check=(int)$code[9];return $remainder<2?$check===$remainder:$check===11-$remainder;
}
/** The same optional activity-line directory used by the web invoice wizard. */
function extension_api_driver_lines(): array {
    return query("SELECT DISTINCT TRIM(line_area) AS line_name FROM global_drivers WHERE line_area IS NOT NULL AND TRIM(line_area) <> '' ORDER BY line_name")->fetchAll(PDO::FETCH_COLUMN);
}

/** Explicit driver registration, independent of invoice creation. Never overwrites an existing driver. */
function extension_api_register_driver(int $tenant,int $actor,array $input,string $tokenHash): array {
    foreach(['nationalCode','driverType','first_name','last_name','mobile','line_area'] as $field){
        if(isset($input[$field])&&!is_string($input[$field]))throw new RuntimeException('اطلاعات راننده معتبر نیست.');
    }
    $driverType=freight_driver_type($input['driverType']??'taxi',$tenant);
    $code=ascii_digits(trim($input['nationalCode']??''));
    if(!extension_api_valid_national_code($code))throw new RuntimeException('کد ملی ده‌رقمی معتبر وارد کنید.');
    $fields=['first_name'=>trim($input['first_name']??''),'last_name'=>trim($input['last_name']??''),
        'mobile'=>normalize_invoice_driver_mobile($input['mobile']??''),'line_area'=>trim($input['line_area']??'')];
    if($fields['first_name']===''||$fields['last_name']===''||mb_strlen($fields['first_name'])>100||mb_strlen($fields['last_name'])>100||mb_strlen($fields['line_area'])>180
        ||preg_match('/[\x00-\x1F\x7F]/u',$fields['first_name'].$fields['last_name'].$fields['line_area']))
        throw new RuntimeException('نام و نام خانوادگی و خط فعالیت معتبر وارد کنید.');
    db()->beginTransaction();
    try {
        $company=query('SELECT is_active FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $identity=AuthRequestContext::extensionActor();
        $lockedActor=query('SELECT auth_version,is_active,company_id FROM users WHERE id=? FOR UPDATE',[$actor])->fetch();
        if(!$company||!(int)$company['is_active']||!$identity||!$lockedActor||!(int)$lockedActor['is_active']||(int)$lockedActor['company_id']!==$tenant||!auth_version_matches($identity['auth_version'],$lockedActor['auth_version']))
            throw new RuntimeException('نشست یا مجوز صدور تغییر کرده است؛ دوباره وارد شوید.');
        if(!query('SELECT token_hash FROM extension_access_tokens WHERE token_hash=? AND user_id=? AND company_id=? AND auth_version=? AND revoked_at IS NULL AND expires_at>NOW() FOR UPDATE',[$tokenHash,$actor,$tenant,$identity['auth_version']])->fetch())
            throw new RuntimeException('نشست افزونه لغو شده است.');
        // Serialize competing registrations of the same national code, including across companies.
        $existing=$driverType==='freight'
            ? query("SELECT id FROM customers WHERE company_id=? AND driver_type='freight' AND national_code=? FOR UPDATE",[$tenant,$code])->fetch()
            : query('SELECT id FROM global_drivers WHERE national_code=? FOR UPDATE',[$code])->fetch();
        if($driverType==='freight')register_freight_customer($tenant,$code,$fields);
        else register_missing_driver($tenant,$code,$fields,true);
        $driver=extension_api_driver($tenant,$code,$driverType);
        if(!$driver)throw new RuntimeException('ثبت راننده تأیید نشد؛ دوباره بررسی کنید.');
        db()->commit();
        return ['driver'=>$driver,'found'=>true,'duplicate'=>(bool)$existing];
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}

function extension_api_payment_input(array $input): array {
    $payments=$input['payments']??[];
    if(!is_array($payments)||count($payments)>8)throw new RuntimeException('روش پرداخت معتبر نیست.');
    $rows=[];
    foreach($payments as $p){if(!is_array($p))throw new RuntimeException('تراکنش پرداخت معتبر نیست.');$rows[]=['method'=>$p['method']??'','amount'=>$p['amount']??'','terminal'=>$p['terminal']??'','tracking'=>$p['tracking']??'','reference'=>$p['reference']??''];}
    return $rows;
}
function extension_api_quote(int $tenant,int $actor,array $input): array {
    $driverType=freight_driver_type($input['driverType']??'taxi',$tenant);
    $code=ascii_digits(trim((string)($input['nationalCode']??'')));
    $driver=extension_api_driver($tenant,$code,$driverType);
    $date=ascii_digits(trim((string)($input['date']??'')));
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!$parsed||$parsed->format('Y-m-d')!==$date||$date>date('Y-m-d'))throw new RuntimeException('تاریخ فاکتور نامعتبر است.');
    $branch=branches_ready()?branch_require($tenant,$actor,$input['branchId']??null):null;
    $selected=normalize_invoice_service_ids($input['serviceIds']??[]);
    $extrasInput=$input['extras']??[];if(!is_array($extrasInput)||count($extrasInput)>20)throw new RuntimeException('خدمات موردی معتبر نیست.');
    $titles=[];$prices=[];foreach($extrasInput as $item){if(!is_array($item))throw new RuntimeException('خدمت موردی معتبر نیست.');$titles[]=$item['title']??'';$prices[]=$item['price']??'';}
    $extras=normalize_invoice_extra_rows($titles,$prices);
    if(!$selected&&!$extras)throw new RuntimeException('حداقل یک خدمت یا آیتم موردی انتخاب کنید.');
    $items=$selected?effective_service_rows($tenant,$date,$selected,$branch,$driverType):[];
    if(count($items)!==count($selected))throw new RuntimeException('یک یا چند خدمت معتبر نیست؛ فهرست را تازه‌سازی کنید.');
    $total=sum_invoice_line_amounts(array_merge($items,$extras));
    $payments=invoice_payment_rows(extension_api_payment_input($input),$total,($input['allowPartial']??false)===true,($input['approveCredit']??false)===true);
    $paid=0;foreach($payments as $p)$paid=invoice_checked_sum($paid,$p['amount']);
    $branches=branches_ready()?branch_choices($tenant,$actor):[];$branchName='بدون شعبه';
    foreach($branches as $b)if((int)$b['id']===$branch)$branchName=(string)$b['name'];
    $newDriver=is_array($input['newDriver']??null)?$input['newDriver']:[];
    $name=$driver?trim($driver['first_name'].' '.$driver['last_name']):trim((string)($input['driverName']??''));
    if(!$driver&&trim((string)($newDriver['first_name']??''))!==''&&trim((string)($newDriver['last_name']??''))!=='')
        $name=trim($newDriver['first_name'].' '.$newDriver['last_name']);
    if($name===''&& !$driver)throw new RuntimeException('نام و نام خانوادگی راننده را وارد کنید.');
    $canonical=['nationalCode'=>$code,'driverType'=>$driverType,'driverName'=>$name,'date'=>$date,'branchId'=>$branch,'services'=>$items,'extras'=>$extras,
        'payments'=>$payments,'total'=>$total,'allowPartial'=>($input['allowPartial']??false)===true,
        'newDriver'=>$newDriver];
    return ['nationalCode'=>$code,'driverType'=>$driverType,'driverName'=>$name,'driverFound'=>(bool)$driver,'date'=>$date,'branchId'=>$branch,'branchName'=>$branchName,
        'services'=>$items,'extras'=>$extras,'total'=>$total,'payments'=>$payments,'paid'=>$paid,'remaining'=>max(0,$total-$paid),
        'allowPartial'=>($input['allowPartial']??false)===true,'approveCredit'=>($input['approveCredit']??false)===true,
        'newDriver'=>is_array($input['newDriver']??null)?$input['newDriver']:[],
        'quoteDigest'=>hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))];
}
function extension_api_create_invoice(int $tenant,int $actor,array $input,string $tokenHash): array {
    $key=(string)($input['requestKey']??'');
    if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('شناسه یکتای صدور نامعتبر است.');
    if(!(bool)query("SHOW TABLES LIKE 'invoice_create_requests'")->fetch())throw new RuntimeException('برای جلوگیری از صدور تکراری، مهاجرت ۰۲۳ دیتابیس لازم است.');
    $payloadForHash=$input;unset($payloadForHash['requestKey'],$payloadForHash['extensionToken']);$requestHash=hash('sha256',json_encode($payloadForHash,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $identity=AuthRequestContext::extensionActor();
        $lockedActor=query('SELECT auth_version,is_active,company_id FROM users WHERE id=? FOR UPDATE',[$actor])->fetch();
        if(!$identity||!$lockedActor||!(int)$lockedActor['is_active']||(int)$lockedActor['company_id']!==$tenant||!auth_version_matches($identity['auth_version'],$lockedActor['auth_version']))
            throw new RuntimeException('نشست یا مجوز صدور تغییر کرده است؛ دوباره وارد شوید.');
        if(!query('SELECT token_hash FROM extension_access_tokens WHERE token_hash=? AND user_id=? AND company_id=? AND auth_version=? AND revoked_at IS NULL AND expires_at>NOW() FOR UPDATE',[$tokenHash,$actor,$tenant,$identity['auth_version']])->fetch())
            throw new RuntimeException('نشست افزونه لغو شده است.');

        $previous=query('SELECT invoice_id,request_hash FROM invoice_create_requests WHERE company_id=? AND user_id=? AND request_key=? FOR UPDATE',[$tenant,$actor,$key])->fetch();
        if($previous&&!hash_equals((string)$previous['request_hash'],$requestHash))throw new RuntimeException('شناسهٔ صدور برای اطلاعات دیگری استفاده شده است.');
        if($previous&&$previous['invoice_id']){
            $number=query('SELECT invoice_number FROM invoices WHERE company_id=? AND id=?',[$tenant,(int)$previous['invoice_id']])->fetchColumn();
            db()->commit();return ['invoiceId'=>(int)$previous['invoice_id'],'invoiceNumber'=>(string)$number,'duplicate'=>true];
        }
        $quote=extension_api_quote($tenant,$actor,$input);$driverFields=$quote['newDriver'];
        if(!$quote['driverFound']){
            foreach(['first_name','last_name','mobile'] as $required)if(trim((string)($driverFields[$required]??''))==='')throw new RuntimeException('نام، نام خانوادگی و همراه رانندهٔ جدید را تکمیل کنید.');
            if(trim((string)($driverFields['first_name']??''))!==''&&trim((string)($driverFields['last_name']??''))!=='')$quote['driverName']=trim($driverFields['first_name'].' '.$driverFields['last_name']);
        }
        $total=$quote['total'];$payments=$quote['payments'];$paid=$quote['paid'];
        if(!is_string($input['quoteDigest']??null)||!hash_equals($quote['quoteDigest'],$input['quoteDigest']))
            throw new RuntimeException('تعرفه یا اطلاعات فاکتور از زمان پیش‌نمایش تغییر کرده است؛ پیش‌نمایش تازه بگیرید.');
        if(!$previous)query('INSERT INTO invoice_create_requests(company_id,user_id,request_key,request_hash) VALUES(?,?,?,?)',[$tenant,$actor,$key,$requestHash]);
        accounting_assert_write_open($tenant,$quote['date']);
        $issueBranch=branches_ready()?branch_require($tenant,$actor,$quote['branchId']):null;
        $customer=$quote['driverType']==='freight'
            ? register_freight_customer($tenant,$quote['nationalCode'],$driverFields)
            : register_missing_driver($tenant,$quote['nationalCode'],$driverFields,true);
        $customerRow=query('SELECT id,driver_type FROM customers WHERE id=? AND company_id=?',[$customer,$tenant])->fetch();
        if(!$customerRow||$customerRow['driver_type']!==$quote['driverType'])throw new RuntimeException('نوع راننده با پرونده مالی شرکت مطابقت ندارد.');
        if($paid>$total&&!invoice_credit_approvals_ready())throw new RuntimeException('برای ثبت دریافت مازاد ابتدا مهاجرت ۰۳۷ دیتابیس لازم است.');
        if($payments)accounting_assert_write_open($tenant,date('Y-m-d'));
        if(!invoice_payment_ledger_ready()&&in_array('pos',array_column($payments,'method'),true))throw new RuntimeException('برای دریافت کارتخوان ابتدا مهاجرت ۰۱۶ دیتابیس لازم است.');
        if($quote['allowPartial']&&!invoice_payment_ledger_ready())throw new RuntimeException('برای ثبت پرداخت جزئی ابتدا مهاجرت ۰۱۶ دیتابیس لازم است.');
        if(!invoice_payment_ledger_ready()&&count($payments)>1)throw new RuntimeException('برای پرداخت چندتراکنشی ابتدا مهاجرت ۰۱۶ دیتابیس لازم است.');
        $payment=$payments[0]['method']??'cash';$reference=count($payments)===1?$payments[0]['tracking']:null;
        $number=insert_invoice_with_short_number($tenant,$customer,$actor,$total,$payment,$payment==='pos'?$reference:null,$quote['date']);
        $invoiceId=(int)db()->lastInsertId();
        query('UPDATE invoices SET driver_type=? WHERE company_id=? AND id=?',[$quote['driverType'],$tenant,$invoiceId]);
        if($issueBranch!==null)query('UPDATE invoices SET branch_id=? WHERE company_id=? AND id=?',[$issueBranch,$tenant,$invoiceId]);
        foreach($quote['services'] as $item)query('INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,?,?,?)',[$tenant,$invoiceId,$item['id'],$item['title'],$item['price']]);
        foreach($quote['extras'] as $item)query('INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,?,?,?)',[$tenant,$invoiceId,null,$item['title'],$item['price']]);
        if(invoice_payment_ledger_ready())create_invoice_payment_rows($tenant,$invoiceId,$actor,$payments);
        $creditInput=['approve_customer_credit'=>$quote['approveCredit']?'1':'0'];
        invoice_confirm_overpayment($tenant,$invoiceId,$total,$paid,$creditInput,'تأیید آگاهانه بستانکاری هنگام صدور از افزونه Chrome');
        query('UPDATE invoice_create_requests SET invoice_id=? WHERE company_id=? AND user_id=? AND request_key=?',[$invoiceId,$tenant,$actor,$key]);
        audit('invoice.create.extension',json_encode(['invoice_id'=>$invoiceId],JSON_THROW_ON_ERROR),$tenant);
        db()->commit();return ['invoiceId'=>$invoiceId,'invoiceNumber'=>$number,'duplicate'=>false];
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
function sodoryar_extension_api_handle(): never {
    header('X-Content-Type-Options: nosniff');
    $op=(string)($_GET['op']??'');
    try{
        if($op==='challenge')extension_api_challenge();
        if($op==='web_session')extension_api_web_session();
        if($op==='login')extension_api_login(extension_api_input());
        if($op==='logout'){
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
            $actor=extension_api_bearer();
            query('UPDATE extension_access_tokens SET revoked_at=NOW() WHERE token_hash=?',[$actor['token_hash']]);audit('extension.logout');extension_api_reply(['loggedOut'=>true]);
        }
        if(in_array($op,['queue','queue_call'],true)){
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
            [$tenant,$actor,$tokenHash]=extension_api_context();extension_api_limit_driver_lookup($tokenHash);
            if(!appointment_ready()||!appointment_intake_ready())extension_api_reply(['error'=>'نوبت‌دهی نیازمند مهاجرت ۰۶۵ است.'],503);
            $input=extension_api_input();$branch=appointment_scope($tenant,$input['branchId']??null);
            if($op==='queue_call'){
                $operation=(string)($input['operation']??'next');
                if(!in_array($operation,['next','call','recall','start','complete'],true))throw new RuntimeException('عملیات فراخوان مجاز نیست.');
                $result=appointment_command($tenant,$branch,$actor,['operation'=>$operation,'appointment_id'=>$input['appointmentId']??0,'booth'=>appointment_booth($tenant,$branch,$actor),'request_key'=>$input['requestKey']??'']);
                extension_api_reply(['ok'=>true,'appointmentId'=>$result['id']]);
            }
            $rows=query("SELECT id,queue_number,status,booth FROM appointments WHERE company_id=? AND branch_id=? AND queue_date=? AND status IN ('waiting','called','serving') ORDER BY id LIMIT 100",[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')])->fetchAll();
            $online=(bool)query('SELECT pager_seen_at>=NOW()-INTERVAL 60 SECOND FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetchColumn();
            extension_api_reply(['rows'=>$rows,'booth'=>appointment_booth($tenant,$branch,$actor),'pagerOnline'=>$online]);
        }
        if($op==='bootstrap')extension_api_bootstrap();
        if($op==='catalog')extension_api_catalog();
        [$tenant,$actor,$tokenHash]=extension_api_context();
        if($op==='lookup'){
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
            extension_api_limit_driver_lookup($tokenHash);
            $input=extension_api_input();$driverType=freight_driver_type($input['driverType']??'taxi',$tenant);$driver=extension_api_driver($tenant,(string)($input['nationalCode']??''),$driverType);extension_api_reply(['found'=>(bool)$driver,'driver'=>$driver,'lines'=>$driver?[]:($driverType==='taxi'?extension_api_driver_lines():[])]);
        }
        if($op==='register_driver'){
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
            extension_api_limit_driver_lookup($tokenHash);
            $result=extension_api_register_driver($tenant,$actor,extension_api_input(),$tokenHash);
            extension_api_reply($result,$result['duplicate']?200:201);
        }
        if($op==='preview'){
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
            extension_api_limit_driver_lookup($tokenHash);
            extension_api_reply(['preview'=>extension_api_quote($tenant,$actor,extension_api_input())]);
        }
        if($op==='create'){
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')extension_api_reply(['error'=>'روش درخواست مجاز نیست.'],405);
            extension_api_limit_driver_lookup($tokenHash);
            $result=extension_api_create_invoice($tenant,$actor,extension_api_input(),$tokenHash);extension_api_reply(['created'=>true]+$result,201);
        }
        extension_api_reply(['error'=>'مسیر API پیدا نشد.'],404);
    }catch(Throwable $ex){
        if($ex instanceof JsonException)extension_api_reply(['error'=>'ساختار دادهٔ درخواست معتبر نیست.'],400);
        error_log('Sodoryar extension API: '.$ex->getCode());
        if($ex instanceof PDOException)extension_api_reply(['error'=>'سرویس افزونه در صدوریار آماده نیست؛ مهاجرت دیتابیس را بررسی کنید.'],503);
        $message=$ex instanceof RuntimeException?$ex->getMessage():'عملیات افزونه انجام نشد. دوباره تلاش کنید.';
        extension_api_reply(['error'=>$message],422);
    }
}


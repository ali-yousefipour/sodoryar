<?php
declare(strict_types=1);

function sms_key_decode(string $encoded): string {
    $key=base64_decode($encoded,true);
    if($key===false||strlen($key)!==32)throw new RuntimeException('کلید رمزنگاری سرویس پیامک تنظیم نشده یا نامعتبر است.');
    return $key;
}
function sms_credentials_encrypt(int $company,string $username,string $password,string $key): string {
    if($company<1||strlen($key)!==32||$username===''||$password===''||strlen($username)>256||strlen($password)>512)throw new RuntimeException('اطلاعات ورود وب‌سرویس معتبر نیست.');
    if(!preg_match('//u',$username)||!preg_match('//u',$password)||preg_match('/[\x00-\x1F\x7F]/',$username.$password))throw new RuntimeException('نویسه غیرمجاز در مشخصات ورود.');
    $nonce=random_bytes(12);$tag='';
    $cipher=openssl_encrypt(json_encode(['username'=>$username,'password'=>$password],JSON_THROW_ON_ERROR),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,'sodoryar:sms:v1:'.$company,16);
    if($cipher===false||strlen($tag)!==16)throw new RuntimeException('رمزنگاری اطلاعات سرویس ناموفق بود.');
    return 'v1.'.base64_encode($nonce.$tag.$cipher);
}
function sms_credentials_decrypt(int $company,string $envelope,string $key): array {
    if($company<1||strlen($key)!==32||!str_starts_with($envelope,'v1.'))throw new RuntimeException('تنظیمات محرمانه پیامک معتبر نیست.');
    $raw=base64_decode(substr($envelope,3),true);
    if($raw===false||strlen($raw)<29||strlen($raw)>4096)throw new RuntimeException('تنظیمات محرمانه پیامک معتبر نیست.');
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'sodoryar:sms:v1:'.$company);
    if($plain===false)throw new RuntimeException('امکان بازیابی اطلاعات محرمانه پیامک وجود ندارد.');
    $v=json_decode($plain,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($v)||!is_string($v['username']??null)||!is_string($v['password']??null)||$v['username']===''||$v['password']==='')throw new RuntimeException('تنظیمات محرمانه پیامک معتبر نیست.');
    return $v;
}
function sms_settings_ready(): bool {
    try{query('SELECT 1 FROM company_sms_settings LIMIT 0');return true;}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function sms_settings_public(int $company): ?array {
    return query('SELECT company_id,provider,enabled,expected_line,revision,connection_status,provider_line,credit_rial,last_check_at,updated_at FROM company_sms_settings WHERE company_id=?',[$company])->fetch()?:null;
}
function sms_settings_secret(int $company): array {
    $row=query('SELECT * FROM company_sms_settings WHERE company_id=?',[$company])->fetch();
    if(!$row||$row['provider']!=='negin')throw new RuntimeException('وب‌سرویس پیامک برای این شرکت تنظیم نشده است.');
    $row['credentials']=sms_credentials_decrypt($company,$row['secret_envelope'],sms_key_decode(config('SMS_ENCRYPTION_KEY')));
    unset($row['secret_envelope']);
    return $row;
}
function sms_settings_save(int $company,int $actor,array $input): void {
    $key=sms_key_decode(config('SMS_ENCRYPTION_KEY'));
    $username=trim((string)($input['username']??''));$password=(string)($input['password']??'');
    $line=ascii_digits(trim((string)($input['expected_line']??'')));
    if($line!==''&&!preg_match('/^\+?[0-9]{3,32}$/D',$line))throw new RuntimeException('شماره خط مورد انتظار معتبر نیست.');
    $enabled=($input['enabled']??'')==='1'?1:0;
    if(($username==='')!==($password===''))throw new RuntimeException('برای تغییر مشخصات ورود، نام کاربری و رمز را با هم وارد کنید.');
    $db=db();$db->beginTransaction();
    try{
        if(!query('SELECT id FROM companies WHERE id=? AND is_active=1 FOR UPDATE',[$company])->fetchColumn())throw new RuntimeException('شرکت فعال نیست.');
        $old=query('SELECT secret_envelope,revision FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        if($username!=='')$envelope=sms_credentials_encrypt($company,$username,$password,$key);
        elseif($old){$envelope=$old['secret_envelope'];sms_credentials_decrypt($company,$envelope,$key);}
        else throw new RuntimeException('نام کاربری و رمز وب‌سرویس الزامی است.');
        if($old){
            query("UPDATE company_sms_settings SET enabled=?,secret_envelope=?,expected_line=?,revision=revision+1,connection_status='unchecked',provider_line=NULL,credit_rial=NULL,last_check_at=NULL,updated_by=? WHERE company_id=?",[$enabled,$envelope,$line?:null,$actor,$company]);
        }else query('INSERT INTO company_sms_settings(company_id,enabled,secret_envelope,expected_line,updated_by) VALUES(?,?,?,?,?)',[$company,$enabled,$envelope,$line?:null,$actor]);
        audit('sms.settings.update',json_encode(['enabled'=>$enabled,'credentials_changed'=>$username!==''],JSON_THROW_ON_ERROR),$company);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

interface SodoryarSmsProvider {
    public function info(array $credentials): array;
    public function send(array $credentials,string $mobile,string $message): array;
    public function status(array $credentials,string $providerId): array;
}
function sms_negin_message_id(mixed $value): ?string {
    if(!is_string($value)&&!is_int($value))return null;
    $id=(string)$value;
    return preg_match('/^-?[1-9][0-9]{0,18}$/D',$id)?$id:null;
}
function sms_negin_result_code(mixed $v): ?int {
    if(is_int($v))return ($v>=-2147483648&&$v<=2147483647)?$v:null;
    if(is_string($v)&&preg_match('/^-?[0-9]{1,9}$/D',$v))return (int)$v;
    return null;
}
function sms_negin_classify_send(object $response): array {
    $ids=$response->pMessageIds->long??[];
    if(!is_array($ids))$ids=[$ids];
    $id=count($ids)===1?sms_negin_message_id($ids[0]):null;
    $code=sms_negin_result_code($response->SendSmsResult??null);
    if($id!==null&&$code!==null&&$code<=0)return ['status'=>'accepted','provider_id'=>$id,'code'=>$code];
    if($id===null&&$code!==null&&$code>0)return ['status'=>'failed','provider_id'=>null,'code'=>$code];
    // Never infer a successful send from a missing response or missing message ID.
    return ['status'=>'unknown','provider_id'=>null,'code'=>$code];
}
final class SodoryarNeginProvider implements SodoryarSmsProvider {
    public function inbox(array $credentials): array {
        $r=$this->call('GetReceivedSms',$this->auth($credentials));
        $code=sms_negin_result_code($r->GetReceivedSmsResult??null);
        if($code===null||$code>0)throw new RuntimeException('دریافت پیامک تأیید نشد؛ صندوق سرویس‌دهنده را بررسی کنید.');
        $rows=$r->pResult->InboxModel??[];
        if(is_object($rows))$rows=[$rows];
        if(!is_array($rows)||count($rows)>1000)throw new RuntimeException('حجم پاسخ صندوق ورودی خارج از قرارداد است.');
        return $rows;
    }
    private const ENDPOINT='https://sms.3300.ir/almassms.asmx';
    private function call(string $operation,array $parameters): object {
        if(!class_exists('SoapClient'))throw new RuntimeException('افزونه SOAP سرور فعال نیست.');
        $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false],'http'=>['timeout'=>8,'follow_location'=>0,'max_redirects'=>0]]);
        $old=ini_get('default_socket_timeout');ini_set('default_socket_timeout','20');
        try{
            // Local pinned service contract; no tenant-controlled URL or remote WSDL.
            $client=new SoapClient(__DIR__.'/almassms.wsdl',['location'=>self::ENDPOINT,'stream_context'=>$ctx,'connection_timeout'=>10,'cache_wsdl'=>WSDL_CACHE_NONE,'trace'=>false,'exceptions'=>true,'soap_version'=>SOAP_1_1,'encoding'=>'UTF-8']);
            $r=$client->__soapCall($operation,[$parameters],['location'=>self::ENDPOINT]);
            if(!is_object($r))throw new RuntimeException('پاسخ وب‌سرویس معتبر نیست.');
            return $r;
        }finally{if($old!==false)ini_set('default_socket_timeout',$old);}
    }
    private function auth(array $credentials): array {
        return ['pUsername'=>$credentials['username'],'pPassword'=>$credentials['password']];
    }
    public function info(array $credentials): array {
        try{
            $r=$this->call('GetInfo',$this->auth($credentials));
            $code=sms_negin_result_code($r->GetInfoResult??null);
            $id=sms_negin_result_code($r->pUserId??null);
            $credit=$r->pCredit??null;
            if($code===null||$code>0||$id===null||$id<=0||(!is_string($credit)&&!is_int($credit))||!preg_match('/^[0-9]{1,18}$/D',(string)$credit))return ['ok'=>false,'code'=>$code];
            $line=is_scalar($r->pSmsNumber??null)?trim((string)$r->pSmsNumber):'';
            if(strlen($line)>160||preg_match('/[\x00-\x1F\x7F]/',$line))$line='';
            return ['ok'=>true,'line'=>$line,'credit_rial'=>(string)$credit,'code'=>$code];
        }catch(Throwable $e){return ['ok'=>false,'code'=>null];}
    }
    public function send(array $credentials,string $mobile,string $message): array {
        if(!preg_match('/^09[0-9]{9}$/D',$mobile)||trim($message)==='')return ['status'=>'failed','provider_id'=>null,'code'=>null];
        try{return sms_negin_classify_send($this->call('SendSms',$this->auth($credentials)+['messages'=>['string'=>[$message]],'mobiles'=>['string'=>[$mobile]]]));}
        catch(Throwable $e){return ['status'=>'unknown','provider_id'=>null,'code'=>null];}
    }
    public function nextInboxes(array $credentials,int $afterId,string $startDate,int $count=100): array {
        if($afterId<0||$count<1||$count>100||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D',$startDate))throw new InvalidArgumentException('Inbox cursor is invalid.');
        $payload=json_encode(['username'=>$credentials['username'],'password'=>$credentials['password'],'id'=>$afterId,'startDate'=>$startDate,'count'=>$count],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $context=stream_context_create(['http'=>['method'=>'POST','timeout'=>20,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>"Content-Type: application/json\r\nAccept: application/json\r\n",'content'=>$payload],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]);
        $body=@file_get_contents('https://sms.3300.ir/api/wsNextInboxes.ashx',false,$context);
        if(!is_string($body)||strlen($body)>1048576)throw new RuntimeException('Negin inbox is unavailable.');
        $response=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($response)||($response['status']??null)!==-1||!is_array($response['data']??null))throw new RuntimeException('Negin inbox response is invalid.');
        $messages=[];
        foreach($response['data'] as $row){
            if(!is_array($row))continue;
            $id=sms_negin_message_id($row['id']??null);
            $idValue=$id===null?false:filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $mobile=is_string($row['mobile']??null)?trim($row['mobile']):'';
            $line=is_string($row['line']??null)?trim($row['line']):'';
            $date=is_string($row['date']??null)?trim($row['date']):'';
            $message=is_string($row['message']??null)?$row['message']:'';
            if($idValue===false)continue;
            $valid=preg_match('/^\+?[0-9]{3,32}$/D',$mobile)&&preg_match('/^[0-9]{3,32}$/D',$line)&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/D',$date)&&$message!==''&&strlen($message)<=2000&&preg_match('//u',$message);
            $messages[]=$valid
                ?['id'=>$idValue,'mobile'=>$mobile,'line'=>$line,'date'=>$date,'message'=>$message]
                :['id'=>$idValue,'mobile'=>'','line'=>'','date'=>'','message'=>''];
        }
        usort($messages,static fn($a,$b)=>$a['id']<=>$b['id']);
        return $messages;
    }
    public function status(array $credentials,string $providerId): array {
        if(sms_negin_message_id($providerId)===null)return ['status'=>'unknown','code'=>null];
        try{
            $r=$this->call('GetMessageStatus',$this->auth($credentials)+['pMessageIds'=>['long'=>[$providerId]]]);
            $ids=$r->pMsgIds->long??[];$statuses=$r->pStatuses->int??[];
            if(!is_array($ids))$ids=[$ids];if(!is_array($statuses))$statuses=[$statuses];
            if(count($ids)!==1||count($statuses)!==1||sms_negin_message_id($ids[0])!==$providerId)return ['status'=>'unknown','code'=>null];
            $code=sms_negin_result_code($statuses[0]);
            return ['status'=>match($code){1=>'delivered',2,16=>'delivery_failed',8=>'accepted',default=>'unknown'},'code'=>$code];
        }catch(Throwable $e){return ['status'=>'unknown','code'=>null];}
    }
}
function sms_provider_for(string $provider): SodoryarSmsProvider {
    if($provider!=='negin')throw new RuntimeException('ارائه‌دهنده پیامک پشتیبانی نمی‌شود.');
    return new SodoryarNeginProvider();
}
function sms_provider_advisory_lock(): string {
    return 'sodoryar_sms_'.substr(hash('sha256',config('DB_NAME')),0,40);
}
function sms_provider_lock_acquire(): bool {
    return (int)query('SELECT GET_LOCK(?,0)',[sms_provider_advisory_lock()])->fetchColumn()===1;
}
function sms_provider_lock_release(): void {
    query('SELECT RELEASE_LOCK(?)',[sms_provider_advisory_lock()])->fetchColumn();
}
function sms_settings_check(int $company,?SodoryarSmsProvider $provider=null): bool {
    if(!sms_provider_lock_acquire())throw new RuntimeException('پردازش پیامک در حال اجراست؛ بعداً آزمون اتصال را انجام دهید.');
    try{return sms_settings_check_locked($company,$provider);}
    finally{sms_provider_lock_release();}
}
function sms_settings_check_locked(int $company,?SodoryarSmsProvider $provider=null): bool {
    $row=sms_settings_secret($company);
    $revision=(int)$row['revision'];
    // Reserve the attempt before network I/O; do not expose provider faults.
    $claimed=query("UPDATE company_sms_settings SET connection_status='checking',last_check_at=NOW() WHERE company_id=? AND revision=? AND (last_check_at IS NULL OR last_check_at<DATE_SUB(NOW(), INTERVAL 30 SECOND))",[$company,$revision])->rowCount();
    if(!$claimed)throw new RuntimeException('لطفاً برای آزمون مجدد اتصال کمی صبر کنید.');
    $provider=$provider??sms_provider_for($row['provider']);
    try{$r=$provider->info($row['credentials']);}catch(Throwable $e){$r=['ok'=>false];}
    $ok=($r['ok']??false)===true;
    if($ok&&$row['expected_line']!==null&&$row['expected_line']!==($r['line']??null))$ok=false;
    $updated=query('UPDATE company_sms_settings SET connection_status=?,provider_line=?,credit_rial=? WHERE company_id=? AND revision=?',[$ok?'verified':'failed',$ok?($r['line']??null):null,$ok?($r['credit_rial']??null):null,$company,$revision])->rowCount();
    audit('sms.settings.check',json_encode(['verified'=>$ok&&$updated>0],JSON_THROW_ON_ERROR),$company);
    return $ok&&$updated>0;
}

function sms_budget_ready():bool {
    try{query('SELECT 1 FROM company_sms_budget LIMIT 0');return true;}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function sms_budget_get(int $company):?array {
    if(!sms_budget_ready())return null;
    return query('SELECT enabled,segment_ceiling_rial,daily_ceiling_rial FROM company_sms_budget WHERE company_id=?',[$company])->fetch()?:null;
}
function sms_budget_amount(mixed $v,int $max):int {
    if(!is_string($v)&&!is_int($v))throw new RuntimeException('مبلغ نامعتبر است.');
    $s=str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'],str_split('01234567890123456789'),trim((string)$v));
    if(!preg_match('/^[0-9]+$/D',$s)&&!preg_match('/^[0-9]{1,3}(?:[,٬][0-9]{3})+$/uD',$s))throw new RuntimeException('قالب مبلغ نامعتبر است.');
    $s=str_replace(['٬',','],'',$s);
    if(!preg_match('/^[0-9]{1,12}$/D',$s)||(int)$s<1||(int)$s>$max)throw new RuntimeException('مبلغ سقف هزینه معتبر نیست.');
    return (int)$s;
}
function sms_budget_save(int $company,int $actor,array $input):void {
    require_permission('sms.settings.manage');if(!sms_budget_ready())throw new RuntimeException('مهاجرت ۰۵۱ لازم است.');
    $enabled=($input['budget_enabled']??'')==='1'?1:0;
    if($enabled&&($input['confirm_rial']??'')!=='1')throw new RuntimeException('واحد ریال و تعرفه حداکثری باید صریحاً تأیید شود.');
    $rate=sms_budget_amount($input['segment_ceiling_rial']??'',1000000);
    $daily=sms_budget_amount($input['daily_ceiling_rial']??'',100000000000);
    if($daily<$rate)throw new RuntimeException('سقف روزانه از هزینه یک بخش کمتر است.');
    $pdo=db();$pdo->beginTransaction();
    try{
        if(!query('SELECT company_id FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetchColumn())throw new RuntimeException('ابتدا تنظیمات حساب را ثبت کنید.');
        query('INSERT INTO company_sms_budget(company_id,enabled,segment_ceiling_rial,daily_ceiling_rial,updated_by) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),segment_ceiling_rial=VALUES(segment_ceiling_rial),daily_ceiling_rial=VALUES(daily_ceiling_rial),updated_by=VALUES(updated_by)',[$company,$enabled,$rate,$daily,$actor]);
        query("UPDATE company_sms_settings SET revision=revision+1 WHERE company_id=?",[$company]);
        audit('sms.budget.update','Budget policy updated',$company);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function sms_budget_estimate(int $company,int $segments):?int {
    $b=sms_budget_get($company);return $b&&$b['enabled']?(int)$b['segment_ceiling_rial']*$segments:null;
}
/** Remaining segments under both conservative credit and daily policy; caller holds settings lock. */
function sms_budget_capacity(int $company,string $scheduled,array $settings):int {
    $b=sms_budget_get($company);if(!$b||!(int)$b['enabled'])return PHP_INT_MAX;
    $rate=(int)$b['segment_ceiling_rial'];
    if($rate<1||$settings['credit_rial']===null)return 0;
    $day=substr($scheduled,0,10);$end=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    $sameDay=(int)query("SELECT COALESCE(SUM(segments),0) FROM sms_queue WHERE company_id=? AND scheduled_at>=? AND scheduled_at<? AND status<>'cancelled'",[$company,$day,$end])->fetchColumn();
    $pending=(int)query("SELECT COALESCE(SUM(segments),0) FROM sms_queue WHERE company_id=? AND (status IN ('queued','processing','unknown') OR (status IN ('accepted','delivered','delivery_failed') AND started_at>=COALESCE(?, '1970-01-01')))",[$company,$settings['last_check_at']??null])->fetchColumn();
    return max(0,min(intdiv((int)$b['daily_ceiling_rial'],$rate)-$sameDay,intdiv((int)$settings['credit_rial'],$rate)-$pending));
}
function sms_budget_check(int $company,int $segments,string $scheduled,array $settings):void {
    if($segments<1||$segments>sms_budget_capacity($company,$scheduled,$settings))throw new RuntimeException('اعتبار یا سقف برآورد هزینه پیامک کافی نیست؛ اعتبار و سیاست هزینه را بررسی کنید.');
}
function sms_budget_worker_credit(array $claimed,SodoryarSmsProvider $provider):bool {
    $q=$claimed['queue'];$company=(int)$q['company_id'];$b=sms_budget_get($company);
    $settings=sms_settings_public($company);
    if(!$settings||(int)$settings['revision']!==(int)$q['settings_revision']||!(int)$settings['enabled']||$settings['connection_status']!=='verified'||!sms_worker_authorized($q))return false;
    if(!$b||!(int)$b['enabled'])return true;
    $today=date('Y-m-d');$tomorrow=(new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
    $attempted=(int)query("SELECT COALESCE(SUM(segments),0) FROM sms_queue WHERE company_id=? AND started_at>=? AND started_at<?",[$company,$today,$tomorrow])->fetchColumn();
    if($attempted*(int)$b['segment_ceiling_rial']>(int)$b['daily_ceiling_rial'])return false;
    try{$info=$provider->info($claimed['credentials']);}catch(Throwable $e){return false;}
    if(($info['ok']??false)!==true||!isset($info['credit_rial'])||!preg_match('/^[0-9]{1,18}$/D',(string)$info['credit_rial'])||($settings['expected_line']!==null&&$settings['expected_line']!==($info['line']??null)))return false;
    query('UPDATE company_sms_settings SET credit_rial=?,last_check_at=NOW() WHERE company_id=? AND revision=?',[$info['credit_rial'],$company,$settings['revision']]);
    $current=sms_settings_public($company);
    return $current&&(int)$current['revision']===(int)$q['settings_revision']&&(int)$info['credit_rial']>=(int)$q['segments']*(int)$b['segment_ceiling_rial'];
}

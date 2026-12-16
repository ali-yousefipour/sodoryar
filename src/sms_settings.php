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
    private const ENDPOINT='https://sms.3300.ir/almassms.asmx';
    private function call(string $operation,array $parameters): object {
        if(!class_exists('SoapClient'))throw new RuntimeException('افزونه SOAP سرور فعال نیست.');
        $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false],'http'=>['timeout'=>20,'follow_location'=>0,'max_redirects'=>0]]);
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

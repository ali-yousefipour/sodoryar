<?php
declare(strict_types=1);

const SMS_MAX_RECIPIENTS=1000;
const SMS_DAILY_SEGMENTS=3000;
const SMS_MAX_SEGMENTS=6;

function sms_queue_ready():bool {
    if(!sms_settings_ready())return false;
    foreach(['sms_campaigns','sms_queue','sms_delivery_logs','sms_templates'] as $t){
        try{query('SELECT 1 FROM '.$t.' LIMIT 0');}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
    }
    return true;
}
function sms_recovery_ready():bool {
    try{query('SELECT failure_stage,send_attempted_at FROM sms_queue LIMIT 0');query('SELECT send_state FROM sms_reminder_occurrences LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02'||$e->getCode()==='42S22')return false;throw $e;}
}
function sms_normalize_phone(string $s):string {
    $s=registry_import_mobile($s);
    if(!preg_match('/^09[0-9]{9}$/D',$s))throw new InvalidArgumentException('شماره همراه نامعتبر است.');
    return $s;
}
/** Count GSM 03.38 septets, or UTF-16 code units for Unicode; never use byte length. */
function sms_segment_info(string $message):array {
    if($message===''||!preg_match('//u',$message)||strlen($message)>10000||preg_match('/[\x00-\x08\x0B\x0E-\x1F\x7F]/',$message))throw new RuntimeException('متن پیامک نامعتبر است.');
    $basic=<<<'GSM'
@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà
GSM;
    $basic.="\n\r";
    $extended="\f^{}\\[~]|€";
    $chars=preg_split('//u',$message,-1,PREG_SPLIT_NO_EMPTY);
    $units=0;$gsm=true;
    foreach($chars as $ch){
        if(str_contains($basic,$ch))$units++;
        elseif(str_contains($extended,$ch))$units+=2;
        else{$gsm=false;break;}
    }
    if(!$gsm){
        $encoded=iconv('UTF-8','UTF-16BE',$message);
        if($encoded===false)throw new RuntimeException('کدگذاری متن پیامک معتبر نیست.');
        $units=intdiv(strlen($encoded),2);
    }
    $single=$gsm?160:70;$multi=$gsm?153:67;
    return ['encoding'=>$gsm?'GSM-7':'Unicode','characters'=>count($chars),'units'=>$units,'segments'=>$units<=$single?1:(int)ceil($units/$multi)];
}
function sms_render_template(string $text,array $values):string {
    if(strlen($text)>10000||trim($text)==='')throw new RuntimeException('متن پیامک الزامی است.');
    $allowed=['driver_name','first_name','last_name','national_code','mobile','driver_code','vehicle_plate','vehicle_model','line_name','company_name','company_phone','document_type','document_number','issue_date','expiry_date','remaining_days','expired_days','taxi_license_number','taxi_license_expiry','operation_license_number','operation_license_expiry','insurance_expiry','inspection_expiry','today'];
    $rendered=preg_replace_callback('/\{\{([a-z_]+)\}\}/',static function($m)use($allowed,$values){
        $key=$m[1];
        if(!in_array($key,$allowed,true)||!isset($values[$key])||trim((string)$values[$key])==='')throw new RuntimeException('متغیر نامعتبر یا فاقد اطلاعات: '.$key);
        return (string)$values[$key];
    },$text);
    if($rendered===null||str_contains($rendered,'{{')||str_contains($rendered,'}}')||trim($rendered)==='')throw new RuntimeException('ساختار متغیرهای قالب معتبر نیست.');
    return $rendered;
}
function sms_audience_context(int $company):array {
    $name=query('SELECT name FROM companies WHERE id=? AND is_active=1',[$company])->fetchColumn();
    if(!$name)throw new RuntimeException('شرکت معتبر نیست.');
    $phone=query('SELECT setting_value FROM app_settings WHERE company_id=? AND setting_key=?',[$company,'company_phone'])->fetchColumn();
    return ['company_name'=>$name,'company_phone'=>$phone?:'','today'=>jalali_datetime(date('Y-m-d'),true)];
}
function sms_audience_manual(string $numbers):array {
    if(strlen($numbers)>50000)throw new RuntimeException('فهرست شماره‌ها بیش از حد مجاز است.');
    $audience=[];$invalid=[];
    foreach(preg_split('/[\s,،;؛]+/u',trim($numbers),-1,PREG_SPLIT_NO_EMPTY)?:[] as $i=>$s){
        try{$phone=sms_normalize_phone($s);$audience[$phone]=['mobile'=>$phone];}
        catch(InvalidArgumentException $e){$invalid[]=['row'=>$i+1,'reason'=>'شماره همراه نامعتبر'];}
    }
    return ['audience'=>$audience,'errors'=>$invalid];
}
function sms_audience_excel(array $upload):array {
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('بارگذاری فایل ناموفق است.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size||$size>SMS_AUDIENCE_MAX_BYTES)throw new RuntimeException('فایل حداکثر ۵ مگابایت باشد.');
    $ext=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
    if(!in_array($ext,['xlsx','csv'],true))throw new RuntimeException('فرمت فایل نامعتبر است.');
    $input=$ext==='xlsx'?registry_import_xlsx($path):registry_import_csv($path);
    return sms_audience_sheet($input);
}
function sms_audience_sheet(iterable $input):array {
    $map=null;$audience=[];$errors=[];$line=0;
    $aliases=['mobile'=>['mobile','شماره همراه','موبایل','شماره تلفن همراه'],'driver_name'=>['driver_name','نام و نام خانوادگی'],'first_name'=>['first_name','نام'],'last_name'=>['last_name','نام خانوادگی'],'national_code'=>['national_code','کد ملی'],'vehicle_plate'=>['vehicle_plate','پلاک خودرو'],'line_name'=>['line_name','خط']];
    foreach($input as $row){
        $line++;if($line>SMS_MAX_RECIPIENTS+1||count($row)>100)throw new RuntimeException('حداکثر ۱۰۰۰ ردیف برای هر ارسال مجاز است.');
        if(!array_filter($row,static fn($v)=>trim((string)$v)!==''))continue;
        if($map===null){
            $map=[];
            foreach($row as $i=>$h){$h=registry_import_text(ltrim((string)$h,"\xEF\xBB\xBF"));foreach($aliases as $field=>$labels)if(in_array($h,$labels,true)){if(isset($map[$field]))throw new RuntimeException('ستون تکراری در فایل.');$map[$field]=$i;}}
            if(!isset($map['mobile']))throw new RuntimeException('ستون شماره همراه در فایل پیدا نشد.');continue;
        }
        $v=[];
        foreach($map as $field=>$i){
            $raw=$row[$i]??'';
            if(is_int($raw)&&$field==='mobile'&&strlen((string)$raw)===10)$raw='0'.$raw;
            if(is_int($raw)&&$field==='national_code')$raw=str_pad((string)$raw,10,'0',STR_PAD_LEFT);
            $v[$field]=registry_import_text((string)$raw);
            if(strlen($v[$field])>512)throw new RuntimeException('طول داده‌های فایل بیش از حد مجاز است.');
        }
        try{$v['mobile']=sms_normalize_phone($v['mobile']??'');}
        catch(InvalidArgumentException $e){$errors[]=['row'=>$line,'reason'=>'شماره همراه نامعتبر'];continue;}
        if(empty($v['driver_name']))$v['driver_name']=trim(($v['first_name']??'').' '.($v['last_name']??''));
        $phone=$v['mobile'];
        if(isset($audience[$phone])&&$audience[$phone]!==$v)throw new RuntimeException('شماره تکراری دارای اطلاعات متفاوت در فایل است؛ برای جلوگیری از پیام شخصی اشتباه فایل را اصلاح کنید.');
        $audience[$phone]=$v;
    }
    return ['audience'=>$audience,'errors'=>$errors];
}
/** Only management at the global level may grant shared-registry SMS access. The token invalidates old previews and queued global sends when the policy changes. */
function sms_registry_policy(int $company):string {
    $value=(string)query("SELECT setting_value FROM app_settings WHERE company_id=? AND setting_key='sms_registry_scope'",[$company])->fetchColumn();
    return preg_match('/^(company|global):[a-f0-9]{32}$/D',$value)?$value:'company:default';
}
function sms_registry_global(string $policy):bool{return str_starts_with($policy,'global:');}
function sms_registry_policy_save(int $company,string $scope):void {
    if(!is_super()||isset($_SESSION['selected_company']))throw new RuntimeException('فقط مدیر کل در مدیریت کل مجاز به تغییر دسترسی بانک رانندگان است.');
    if($company<1||!in_array($scope,['company','global'],true)||!sms_queue_ready()||!sms_recovery_ready()||!sms_reminders_ready())throw new RuntimeException('شرکت، محدوده یا ساختار پیامک معتبر نیست.');
    $db=db();$db->beginTransaction();
    try{
        if(!query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$company])->fetchColumn())throw new RuntimeException('شرکت یافت نشد.');
        query('SELECT company_id FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        $old=sms_registry_policy($company);
        if(sms_registry_global($old)===($scope==='global')){$db->commit();return;}
        $token=$scope.':'.bin2hex(random_bytes(16));
        query("INSERT INTO app_settings(company_id,setting_key,setting_value) VALUES(?,'sms_registry_scope',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)",[$company,$token]);
        // Existing automatic rules must be explicitly reviewed and enabled again; old global recipients must not be sent.
        query('UPDATE sms_reminder_rules SET enabled=0,revision=revision+1 WHERE company_id=? AND enabled=1',[$company]);
        query("UPDATE sms_reminder_occurrences o JOIN sms_campaigns c ON c.id=o.campaign_id JOIN sms_queue q ON q.campaign_id=c.id AND q.company_id=c.company_id SET o.send_state='cancelled' WHERE c.company_id=? AND o.send_state='queued' AND q.status='queued' AND JSON_UNQUOTE(JSON_EXTRACT(q.document_guard,'$.identity_key'))=o.identity_key AND JSON_UNQUOTE(JSON_EXTRACT(q.document_guard,'$.expiry_date'))=CAST(o.expiry_date AS CHAR) AND JSON_EXTRACT(q.document_guard,'$.registry_policy') IS NOT NULL",[$company]);
        $cancelled=query("UPDATE sms_queue SET status='cancelled',finished_at=NOW() WHERE company_id=? AND status='queued' AND JSON_EXTRACT(document_guard,'$.registry_policy') IS NOT NULL",[$company])->rowCount();
        audit('sms.registry_scope.change',json_encode(['scope'=>$scope,'cancelled'=>$cancelled],JSON_THROW_ON_ERROR),$company);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
/** Shared data may extend the audience only under an explicit company grant; never join another company's customer rows. */
function sms_registry_audience_from(int $company,string $policy):array {
    if(!sms_registry_global($policy))return ['customers c LEFT JOIN global_drivers g ON g.national_code=c.national_code',[]];
    return ["(SELECT id,company_id,national_code,first_name,last_name,mobile,line_area,line_code FROM customers WHERE company_id=? UNION ALL SELECT g0.id,?,g0.national_code,g0.first_name,g0.last_name,g0.mobile,NULL,NULL FROM global_drivers g0 WHERE NOT EXISTS (SELECT 1 FROM customers tc WHERE tc.company_id=? AND tc.national_code=g0.national_code)) c LEFT JOIN global_drivers g ON g.national_code=c.national_code",[$company,$company,$company]];
}
function sms_worker_registry_scope_current(array $queue):bool {
    if(empty($queue['document_guard']))return true;
    try{$guard=json_decode((string)$queue['document_guard'],true,16,JSON_THROW_ON_ERROR);}catch(Throwable){return false;}
    if(!is_array($guard))return false;
    if(!isset($guard['registry_policy']))return true;
    $policy=sms_registry_policy((int)$queue['company_id']);
    return sms_registry_global($policy)&&is_string($guard['registry_policy'])&&hash_equals($policy,$guard['registry_policy']);
}
/** Current shared line catalog and company-specific assignments. */
function sms_line_catalog(int $company):array {
    require_permission('customers.view');
    $shared=[];$global=sms_registry_global(sms_registry_policy($company));
    $scope=$global?'':' AND EXISTS (SELECT 1 FROM customers c WHERE c.company_id=? AND c.national_code=global_drivers.national_code)';
    foreach(query("SELECT DISTINCT TRIM(line_area) line_name,SHA2(TRIM(line_area),256) line_key FROM global_drivers WHERE line_area IS NOT NULL AND TRIM(line_area)<>''".$scope." ORDER BY line_name,line_key",$global?[]:[$company])->fetchAll() as $row){
        $shared['registry-line:'.$row['line_key']]=$row['line_name'];
    }
    $local=query("SELECT DISTINCT line_area FROM customers WHERE company_id=? AND line_area IS NOT NULL AND TRIM(line_area)<>'' ORDER BY line_area",[$company])->fetchAll(PDO::FETCH_COLUMN);
    return ['shared'=>$shared,'local'=>$local];
}
/** Unprefixed legacy values still match only local assignments (including existing reminder rules). */
function sms_line_filters(array $lines):array {
    if(count($lines)>100)throw new RuntimeException('تعداد خطوط انتخابی بیش از حد مجاز است.');
    $local=[];$shared=[];
    foreach($lines as $line){
        if(!is_string($line)||trim($line)===''||strlen($line)>720)throw new RuntimeException('خط نامعتبر است.');
        if(preg_match('/^registry-line:([0-9a-f]{64})$/D',$line,$m))$shared[]=$m[1];
        else $local[]=$line;
    }
    $local=array_values(array_unique($local));$shared=array_values(array_unique($shared));
    $parts=[];$params=[];
    if($local){$parts[]='c.line_area IN ('.implode(',',array_fill(0,count($local),'?')).')';array_push($params,...$local);}
    if($shared){$parts[]='SHA2(TRIM(g.line_area),256) IN ('.implode(',',array_fill(0,count($shared),'?')).')';array_push($params,...$shared);}
    return [$parts?'('.implode(' OR ',$parts).')':'',$params,$shared];
}
function sms_line_display(array $row,array $shared):array {
    $reference=(string)($row['registry_line_name']??'');
    if($reference!==''&&(trim((string)($row['line_name']??''))===''||in_array(hash('sha256',$reference),$shared,true))){
        $row['line_name']=$reference;$row['driver_code']=$row['registry_line_code'];
    }
    unset($row['registry_line_name'],$row['registry_line_code']);
    return $row;
}
/** Resolve company-owned or expressly granted shared registry recipients. */
function sms_audience_customers(int $company,string $mode,array $lines=[],string $search=''):array {
    require_permission('customers.view');
    $policy=sms_registry_policy($company);[$from,$fromParams]=sms_registry_audience_from($company,$policy);
    $where=['c.company_id=?'];$params=[$company];$shared=[];
    if($mode==='lines'){
        [$filter,$lineParams,$shared]=sms_line_filters($lines);
        if($filter==='')throw new RuntimeException('حداقل یک خط معتبر انتخاب کنید.');
        $where[]=$filter;array_push($params,...$lineParams);
    }elseif($mode==='search'){
        $search=trim($search);if(strlen($search)<3||strlen($search)>160)throw new RuntimeException('عبارت جستجو معتبر نیست.');
        $s='%'.str_replace(['!','%','_'],['!!','!%','!_'],registry_import_digits($search)).'%';
        $where[]="(CONCAT(COALESCE(NULLIF(g.first_name,''),c.first_name),' ',COALESCE(NULLIF(g.last_name,''),c.last_name)) LIKE ? ESCAPE '!' OR c.national_code LIKE ? ESCAPE '!' OR COALESCE(NULLIF(g.mobile,''),c.mobile) LIKE ? ESCAPE '!' OR g.vehicle_plate LIKE ? ESCAPE '!')";
        array_push($params,$s,$s,$s,$s);
    }elseif($mode!=='all')throw new RuntimeException('گروه مخاطبان معتبر نیست.');
    $sql="SELECT c.national_code,COALESCE(NULLIF(g.first_name,''),c.first_name) first_name,COALESCE(NULLIF(g.last_name,''),c.last_name) last_name,COALESCE(NULLIF(g.mobile,''),c.mobile) mobile,c.line_area line_name,c.line_code driver_code,TRIM(g.line_area) registry_line_name,g.line_code registry_line_code,g.vehicle_plate FROM ".$from." WHERE ".implode(' AND ',$where).' ORDER BY c.national_code LIMIT '.(SMS_MAX_RECIPIENTS+1);
    $rows=query($sql,[...$fromParams,...$params])->fetchAll();
    if(count($rows)>SMS_MAX_RECIPIENTS)throw new RuntimeException('تعداد نتایج بیش از ۱۰۰۰ است؛ گروه مخاطبان را محدود کنید.');
    $audience=[];$errors=[];
    foreach($rows as $i=>$r){
        $r=sms_line_display($r,$shared);
        try{$r['mobile']=sms_normalize_phone((string)$r['mobile']);}
        catch(InvalidArgumentException $e){$errors[]=['row'=>$i+1,'reason'=>'مخاطب فاقد شماره همراه معتبر'];continue;}
        $r['driver_name']=trim($r['first_name'].' '.$r['last_name']);$phone=$r['mobile'];
        if(sms_registry_global($policy))$r['document_guard']=['registry_policy'=>$policy,'national_code'=>$r['national_code']];
        if(isset($audience[$phone])&&$audience[$phone]!==$r)throw new RuntimeException('چند راننده شماره مشترک دارند؛ گروه را محدود کنید تا اطلاعات شخصی اشتباه ارسال نشود.');
        $audience[$phone]=$r;
    }
    return ['audience'=>$audience,'errors'=>$errors];
}
function sms_schedule_date(string $date,string $clock):string {
    if(trim($date)===''&&trim($clock)==='')return date('Y-m-d H:i:s');
    require_permission('sms.schedules.manage');
    $date=ascii_digits(trim($date));$clock=ascii_digits(trim($clock));
    if(preg_match('/^1[34]\d{2}[\/-]/D',$date))$date=jalali_to_gregorian_date($date);
    $raw=$date.' '.$clock;
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$raw);
    if(!$dt||$dt->format('Y-m-d H:i')!==$raw||$dt->getTimestamp()<time()-60||$dt->getTimestamp()>time()+30*86400)throw new RuntimeException('زمان ارسال باید معتبر و حداکثر تا ۳۰ روز آینده باشد.');
    return $dt->format('Y-m-d H:i:s');
}
function sms_build_preview(int $company,int $actor,array $input,array $upload=[]):array {
    $s=sms_settings_public($company);
    if(!$s||(int)$s['enabled']!==1||$s['connection_status']!=='verified')throw new RuntimeException('ابتدا حساب مستقل و اتصال پیامک شرکت را فعال و تأیید کنید.');
    $kind=(string)($input['kind']??'normal');$mode=(string)($input['audience_mode']??'manual');
    $registryPolicy=sms_registry_policy($company);
    if($kind==='test'){
        require_permission('sms.settings.manage');
        $phone=sms_normalize_phone((string)($input['numbers']??''));
        $source=['audience'=>[$phone=>['mobile'=>$phone]],'errors'=>[]];
        $body='پیامک آزمایشی اتصال صدوریار';$title='آزمون پیامک';$schedule=date('Y-m-d H:i:s');$mode='manual';
    }else{
        require_permission('sms.send');
        $source=match($kind){
            'excel'=>sms_audience_excel($upload),
            'taxi_license','operation_license','insurance','inspection'=>sms_audience_documents($company,$kind,$input),
            'normal'=>$mode==='manual'?sms_audience_manual((string)($input['numbers']??'')):sms_audience_customers($company,$mode,(array)($input['lines']??[]),(string)($input['search']??'')),
            default=>throw new RuntimeException('نوع پیامک در این نسخه پشتیبانی نمی‌شود.')
        };
        if(in_array($kind,['taxi_license','operation_license','insurance','inspection'],true))$mode='documents';
        $body=trim((string)($input['body']??''));$title=trim((string)($input['title']??''));$schedule=sms_schedule_date((string)($input['schedule_date']??''),(string)($input['schedule_time']??''));
        $template=filter_var($input['template_id']??null,FILTER_VALIDATE_INT);
        if($template&&$body===''){
            $body=(string)query('SELECT body FROM sms_templates WHERE id=? AND company_id=? AND archived_at IS NULL',[$template,$company])->fetchColumn();
            if($body==='')throw new RuntimeException('قالب متعلق به شرکت نیست یا بایگانی شده است.');
        }
    }
    if($title===''||mb_strlen($title)>160)throw new RuntimeException('عنوان عملیات الزامی و حداکثر ۱۶۰ نویسه است.');
    $audience=$source['audience'];
    $excluded=sms_audience_manual((string)($input['excluded']??''));
    if($excluded['errors'])throw new RuntimeException('فهرست استثنا دارای شماره نامعتبر است.');
    foreach(array_keys($excluded['audience']) as $mobile)unset($audience[$mobile]);
    if(!$audience&&!empty($input['lines'])&&in_array($mode,['lines','documents'],true))throw new RuntimeException('در خطوط انتخاب‌شده و فیلترهای فعلی، گیرنده مجاز دارای شماره همراه معتبر پیدا نشد.');
    if(!$audience||count($audience)>SMS_MAX_RECIPIENTS)throw new RuntimeException('تعداد گیرندگان معتبر باید بین ۱ و ۱۰۰۰ باشد.');
    if(count($audience)>1)require_permission('sms.send_bulk');
    $context=sms_audience_context($company);$recipients=[];$segments=0;
    foreach($audience as $phone=>$values){
        $text=sms_render_template($body,$values+$context);$info=sms_segment_info($text);
        if($info['segments']>SMS_MAX_SEGMENTS)throw new RuntimeException('متن نهایی حداقل یک گیرنده بیش از ۶ بخش است.');
        $segments+=$info['segments'];
        $recipients[]=['mobile'=>$phone,'message'=>$text,'segments'=>$info['segments'],'encoding'=>$info['encoding'],'document_guard'=>$values['document_guard']??null,'display'=>array_intersect_key($values,array_flip(['driver_name','national_code','vehicle_plate','line_name','document_type','document_number','expiry_date','remaining_days','expired_days','expiry_quality','last_sms']))];
    }
    if($segments>SMS_DAILY_SEGMENTS)throw new RuntimeException('تعداد بخش‌ها بیش از سقف ارسال شرکت است.');
    if(in_array($mode,['lines','search','all','documents'],true)&&!hash_equals($registryPolicy,sms_registry_policy($company)))throw new RuntimeException('محدوده دسترسی بانک رانندگان تغییر کرد؛ پیش‌نمایش را دوباره بسازید.');
    return ['company'=>$company,'actor'=>$actor,'revision'=>(int)$s['revision'],'registry_policy'=>$registryPolicy,'kind'=>$kind,'audience_mode'=>$kind==='excel'?'excel':$mode,'requires_schedule'=>$schedule>date('Y-m-d H:i:s'),'title'=>$title,'body'=>$body,'scheduled_at'=>$schedule,'recipients'=>$recipients,'segments'=>$segments,'errors'=>$source['errors'],'request_key'=>bin2hex(random_bytes(32)),'expires'=>time()+900];
}
/** The preview is immutable and bound to the active company and actor. */
function sms_enqueue_preview(array $p,int $company,int $actor):int {
    if($p['company']!==$company||$p['actor']!==$actor||$p['expires']<time())throw new RuntimeException('پیش‌نمایش معتبر نیست یا منقضی شده است.');
    if($p['kind']==='test')require_permission('sms.settings.manage');else require_permission('sms.send');
    if(count($p['recipients'])>1)require_permission('sms.send_bulk');
    if($p['requires_schedule'])require_permission('sms.schedules.manage');
    if(in_array($p['audience_mode'],['lines','search','all','documents'],true))require_permission('customers.view');
    $db=db();$db->beginTransaction();
    try{
        $settings=query('SELECT enabled,revision,connection_status,credit_rial,last_check_at FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        if(!$settings||(int)$settings['enabled']!==1||(int)$settings['revision']!==$p['revision']||$settings['connection_status']!=='verified')throw new RuntimeException('تنظیمات حساب پیامک پس از پیش‌نمایش تغییر کرده است.');
        if(in_array($p['audience_mode'],['lines','search','all','documents'],true)&&!hash_equals(sms_registry_policy($company),(string)($p['registry_policy']??'company:default')))throw new RuntimeException('محدوده دسترسی بانک رانندگان تغییر کرده است؛ پیش‌نمایش تازه لازم است.');
        $existing=query('SELECT id FROM sms_campaigns WHERE company_id=? AND request_key=?',[$company,$p['request_key']])->fetchColumn();
        if($existing){$db->commit();return (int)$existing;}
        sms_budget_check($company,$p['segments'],$p['scheduled_at'],$settings);
        $day=substr($p['scheduled_at'],0,10);
        $end=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $reserved=(int)query("SELECT COALESCE(SUM(q.segments),0) FROM sms_queue q WHERE q.company_id=? AND q.scheduled_at>=? AND q.scheduled_at<? AND q.status<>'cancelled'",[$company,$day,$end])->fetchColumn();
        if($reserved+$p['segments']>SMS_DAILY_SEGMENTS)throw new RuntimeException('سقف روزانه بخش‌های پیامک این شرکت تکمیل شده است.');
        query('INSERT INTO sms_campaigns(company_id,actor_id,settings_revision,request_key,kind,audience_mode,requires_schedule,title,template_body,recipient_count,segment_count,scheduled_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$company,$actor,$p['revision'],$p['request_key'],$p['kind'],$p['audience_mode'],(int)$p['requires_schedule'],$p['title'],$p['body'],count($p['recipients']),$p['segments'],$p['scheduled_at']]);
        $id=(int)$db->lastInsertId();
        foreach($p['recipients'] as $r)query('INSERT INTO sms_queue(company_id,campaign_id,mobile,message,segments,scheduled_at,document_guard) VALUES(?,?,?,?,?,?,?)',[$company,$id,$r['mobile'],$r['message'],$r['segments'],$p['scheduled_at'],isset($r['document_guard'])?json_encode($r['document_guard'],JSON_THROW_ON_ERROR):null]);
        audit('sms.campaign.enqueue',json_encode(['campaign_id'=>$id,'count'=>count($p['recipients']),'segments'=>$p['segments']],JSON_THROW_ON_ERROR),$company);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sms_cancel_campaign(int $company,int $actor,int $id):void {
    require_permission('sms.send');
    $db=db();$db->beginTransaction();
    try{
        query('SELECT company_id FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        $campaign=query('SELECT actor_id,audience_mode FROM sms_campaigns WHERE id=? AND company_id=? FOR UPDATE',[$id,$company])->fetch();
        if(!$campaign||(!can('sms.reports.view')&&(int)$campaign['actor_id']!==$actor))throw new RuntimeException('عملیات ارسال در محدوده دسترسی شما نیست.');
        $count=query("UPDATE sms_queue SET status='cancelled',finished_at=NOW() WHERE company_id=? AND campaign_id=? AND status='queued'",[$company,$id])->rowCount();
        if($campaign['audience_mode']==='reminder'&&function_exists('sms_reminders_ready')&&sms_reminders_ready())query("UPDATE sms_reminder_occurrences SET send_state='cancelled' WHERE campaign_id=? AND send_state='queued'",[$id]);
        audit('sms.campaign.cancel',json_encode(['campaign_id'=>$id,'cancelled'=>$count],JSON_THROW_ON_ERROR),$company);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sms_retry_preflight_campaign(int $company,int $actor,int $id):int {
    require_permission('sms.send');
    if(!sms_recovery_ready())throw new RuntimeException('مهاجرت ۰۵۳ لازم است.');
    $db=db();$db->beginTransaction();
    try{
        $settings=query('SELECT revision,enabled,connection_status FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        $campaign=query('SELECT * FROM sms_campaigns WHERE id=? AND company_id=? FOR UPDATE',[$id,$company])->fetch();
        if(!$settings||!$campaign||(!can('sms.reports.view')&&(int)$campaign['actor_id']!==$actor))throw new RuntimeException('عملیات ارسال در محدوده دسترسی شما نیست.');
        if(!(int)$settings['enabled']||$settings['connection_status']!=='verified'||(int)$settings['revision']!==(int)$campaign['settings_revision']||!sms_worker_authorized($campaign))throw new RuntimeException('تنظیمات یا مجوز ارسال تغییر کرده است؛ ابتدا حساب را تأیید و پیش‌نمایش تازه بسازید.');
        // Retry only definitely failed attempts: preflight failures never reached the provider,
        // and provider_rejected means the provider explicitly rejected the send. Unknown results stay untouched.
        $failedRows=query("SELECT id,company_id,document_guard FROM sms_queue WHERE company_id=? AND campaign_id=? AND status='failed' AND ((failure_stage='preflight' AND send_attempted_at IS NULL) OR (failure_stage='provider_rejected' AND send_attempted_at IS NOT NULL AND provider_code>0)) ORDER BY id FOR UPDATE",[$company,$id])->fetchAll();
        $ids=array_column(array_filter($failedRows,'sms_worker_registry_scope_current'),'id');
        if(!$ids){$db->commit();return 0;}
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $n=query("UPDATE sms_queue SET status='queued',scheduled_at=NOW(),started_at=NULL,finished_at=NULL,send_attempted_at=NULL,provider_id=NULL,provider_code=NULL,last_delivery_check=NULL,failure_stage=NULL WHERE company_id=? AND campaign_id=? AND status='failed' AND ((failure_stage='preflight' AND send_attempted_at IS NULL) OR (failure_stage='provider_rejected' AND send_attempted_at IS NOT NULL AND provider_code>0)) AND id IN ($marks)",[$company,$id,...$ids])->rowCount();
        if($campaign['audience_mode']==='reminder')query("UPDATE sms_reminder_occurrences SET send_state='queued' WHERE campaign_id=? AND send_state IN ('retryable','failed')",[$id]);
        audit('sms.campaign.retry_definite_failures',json_encode(['campaign_id'=>$id,'count'=>$n],JSON_THROW_ON_ERROR),$company);
        $db->commit();return $n;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sms_template_save(int $company,int $actor,array $input):void {
    require_permission('sms.templates.manage');
    $title=trim((string)($input['title']??''));$body=trim((string)($input['body']??''));
    if($title===''||mb_strlen($title)>160||$body===''||strlen($body)>10000)throw new RuntimeException('عنوان یا متن قالب معتبر نیست.');
    $vars=array_fill_keys(['driver_name','first_name','last_name','national_code','mobile','driver_code','vehicle_plate','vehicle_model','line_name','company_name','company_phone','document_type','document_number','issue_date','expiry_date','remaining_days','expired_days','taxi_license_number','taxi_license_expiry','operation_license_number','operation_license_expiry','insurance_expiry','inspection_expiry','today'],'نمونه');
    sms_render_template($body,$vars);
    $id=filter_var($input['template_id']??null,FILTER_VALIDATE_INT);
    if($id){
        if(!query('SELECT id FROM sms_templates WHERE id=? AND company_id=? AND archived_at IS NULL',[$id,$company])->fetchColumn())throw new RuntimeException('قالب در محدوده دسترسی شرکت نیست.');
        query('UPDATE sms_templates SET title=?,body=? WHERE id=? AND company_id=? AND archived_at IS NULL',[$title,$body,$id,$company]);
    }else{query('INSERT INTO sms_templates(company_id,title,body,created_by) VALUES(?,?,?,?)',[$company,$title,$body,$actor]);$id=(int)db()->lastInsertId();}
    audit('sms.template.save','template_id='.$id,$company);
}
function sms_template_archive(int $company,int $id):void {
    require_permission('sms.templates.manage');
    if(!query('UPDATE sms_templates SET archived_at=NOW() WHERE id=? AND company_id=? AND archived_at IS NULL',[$id,$company])->rowCount())throw new RuntimeException('قالب متعلق به شرکت نیست یا قبلاً بایگانی شده است.');
    audit('sms.template.archive','template_id='.$id,$company);
}
/** Verify queued actor's current role and permissions independently of a browser session. */
function sms_worker_authorized(array $campaign):bool {
    $company=(int)$campaign['company_id'];$actor=(int)$campaign['actor_id'];
    $u=query('SELECT u.role,u.company_id,u.is_active,c.is_active company_active FROM users u JOIN companies c ON c.id=? WHERE u.id=?',[$company,$actor])->fetch();
    if(!$u||!(int)$u['is_active']||!(int)$u['company_active']||!sodoryar_company_entitlement($company)['allowed'])return false;
    if($u['role']==='superadmin')return true;
    if((int)$u['company_id']!==$company)return false;
    if($u['role']==='company_admin')return true;
    if($u['role']!=='operator'||$campaign['kind']==='test')return false;
    $permissions=effective_operator_permissions($actor,$company);
    return in_array('sms.send',$permissions,true)&&((int)$campaign['recipient_count']===1||in_array('sms.send_bulk',$permissions,true))
        &&(!(int)$campaign['requires_schedule']||in_array('sms.schedules.manage',$permissions,true))
        &&(!in_array($campaign['audience_mode'],['lines','search','all','documents','reminder'],true)||in_array('customers.view',$permissions,true))
        &&($campaign['audience_mode']!=='reminder'||in_array('sms.reminders.manage',$permissions,true));
}
function sms_worker_log(int $id,string $status,?int $code):void {
    query('INSERT INTO sms_delivery_logs(queue_id,status,provider_code) VALUES(?,?,?)',[$id,$status,$code]);
}
/** Reserve one row before I/O; settings row serializes workers per company. */
function sms_worker_claim():?array {
    $db=db();$db->beginTransaction();
    try{
        $company=query("SELECT q.company_id FROM sms_queue q JOIN company_sms_settings s ON s.company_id=q.company_id WHERE q.status='queued' AND q.scheduled_at<=NOW() AND (s.last_attempt_at IS NULL OR s.last_attempt_at<=DATE_SUB(NOW(),INTERVAL 5 SECOND)) AND NOT EXISTS (SELECT 1 FROM sms_queue x WHERE x.company_id=q.company_id AND x.status='processing') ORDER BY q.scheduled_at,q.id LIMIT 1")->fetchColumn();
        if(!$company){$db->commit();return null;}
        $company=(int)$company;
        $s=query('SELECT * FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        if(!$s||($s['last_attempt_at']!==null&&strtotime($s['last_attempt_at'])>time()-5)||query("SELECT id FROM sms_queue WHERE company_id=? AND status='processing' LIMIT 1 FOR UPDATE",[$company])->fetchColumn()){$db->commit();return null;}
        $q=query("SELECT q.*,c.actor_id,c.kind,c.audience_mode,c.requires_schedule,c.settings_revision,c.recipient_count FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id AND c.company_id=q.company_id WHERE q.company_id=? AND q.status='queued' AND q.scheduled_at<=NOW() ORDER BY q.scheduled_at,q.id LIMIT 1 FOR UPDATE",[$company])->fetch();
        if(!$q){$db->commit();return null;}
        if(!(int)$s['enabled']||$s['connection_status']!=='verified'||(int)$s['revision']!==(int)$q['settings_revision']||!sms_worker_authorized($q)||!sms_worker_registry_scope_current($q)){
            query("UPDATE sms_queue SET status='failed',failure_stage='preflight',send_attempted_at=NULL,finished_at=NOW() WHERE id=? AND company_id=? AND status='queued'",[$q['id'],$company]);
            if(function_exists('sms_reminder_occurrence_state'))sms_reminder_occurrence_state($q,'retryable');
            sms_worker_log((int)$q['id'],'failed',null);$db->commit();return ['skipped'=>true];
        }
        if(($q['audience_mode']==='documents'&&!sms_document_guard_current($q))||($q['audience_mode']==='reminder'&&!sms_reminder_guard_current($q))){
            query("UPDATE sms_queue SET status='cancelled',finished_at=NOW() WHERE id=? AND company_id=? AND status='queued'",[$q['id'],$company]);if(function_exists('sms_reminder_occurrence_state'))sms_reminder_occurrence_state($q,'cancelled');sms_worker_log((int)$q['id'],'cancelled',null);$db->commit();return ['skipped'=>true];
        }
        $day=date('Y-m-d');$end=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $attempted=(int)query('SELECT COALESCE(SUM(segments),0) FROM sms_queue WHERE company_id=? AND started_at>=? AND started_at<?',[$company,$day,$end])->fetchColumn();
        if($attempted+(int)$q['segments']>SMS_DAILY_SEGMENTS){
            query("UPDATE sms_queue SET scheduled_at=? WHERE id=? AND company_id=? AND status='queued'",[$end.' 00:00:00',$q['id'],$company]);
            $db->commit();return ['skipped'=>true];
        }
        try{$creds=sms_credentials_decrypt($company,$s['secret_envelope'],sms_key_decode(config('SMS_ENCRYPTION_KEY')));}
        catch(Throwable $e){query("UPDATE sms_queue SET status='failed',failure_stage='preflight',send_attempted_at=NULL,finished_at=NOW() WHERE id=? AND company_id=?",[$q['id'],$company]);if(function_exists('sms_reminder_occurrence_state'))sms_reminder_occurrence_state($q,'retryable');sms_worker_log((int)$q['id'],'failed',null);$db->commit();return ['skipped'=>true];}
        query("UPDATE sms_queue SET status='processing',started_at=NOW() WHERE id=? AND company_id=? AND status='queued'",[$q['id'],$company]);
        query('UPDATE company_sms_settings SET last_attempt_at=NOW() WHERE company_id=?',[$company]);
        sms_worker_log((int)$q['id'],'processing',null);
        $db->commit();return ['queue'=>$q,'provider'=>$s['provider'],'credentials'=>$creds];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sms_worker_finish(array $q,array $result):void {
    $status=$result['status']??'unknown';
    $id=sms_negin_message_id($result['provider_id']??null);
    if(!in_array($status,['accepted','failed','unknown'],true)||($status==='accepted'&&$id===null))$status='unknown';
    $code=sms_negin_result_code($result['code']??null);
    $db=db();$db->beginTransaction();
    try{
        $failureStage=$status==='failed'?((($result['failure_stage']??'')==='preflight'||empty($result['send_attempted']))?'preflight':'provider_rejected'):null;
        $n=query("UPDATE sms_queue SET status=?,provider_id=?,provider_code=?,failure_stage=?,finished_at=NOW() WHERE id=? AND company_id=? AND status='processing'",[$status,$status==='accepted'?$id:null,$code,$failureStage,$q['id'],$q['company_id']])->rowCount();
        if($n){if(function_exists('sms_reminder_occurrence_state'))sms_reminder_occurrence_state($q,$status==='accepted'?'accepted':($status==='unknown'?'unknown':($failureStage==='preflight'?'retryable':'failed')));sms_worker_log((int)$q['id'],$status,$code);}
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sms_worker_mark_send_attempt(array $q):bool {
    $db=db();$db->beginTransaction();
    try{
        $s=query('SELECT revision,enabled,connection_status FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$q['company_id']])->fetch();
        if(!$s||!(int)$s['enabled']||$s['connection_status']!=='verified'||(int)$s['revision']!==(int)($q['settings_revision']??0)||!sms_worker_registry_scope_current($q)||!sms_worker_authorized($q)){$db->commit();return false;}
        $ok=query("UPDATE sms_queue SET send_attempted_at=NOW() WHERE id=? AND company_id=? AND status='processing' AND send_attempted_at IS NULL",[$q['id'],$q['company_id']])->rowCount()===1;
        $db->commit();return $ok;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sms_worker_recover():void {
    // A dead worker could have sent successfully. Mark unknown, never requeue automatically.
    $rows=query("SELECT id,company_id FROM sms_queue WHERE status='processing' AND started_at<DATE_SUB(NOW(), INTERVAL 10 MINUTE) LIMIT 100")->fetchAll();
    foreach($rows as $q)sms_worker_finish($q,['status'=>'unknown']);
}
function sms_worker_delivery_once():bool {
    $q=query("SELECT q.id,q.company_id,q.provider_id,c.settings_revision FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id AND c.company_id=q.company_id JOIN company_sms_settings s ON s.company_id=q.company_id AND s.revision=c.settings_revision WHERE q.status='accepted' AND q.provider_id IS NOT NULL AND q.finished_at>DATE_SUB(NOW(),INTERVAL 7 DAY) AND (q.last_delivery_check IS NULL OR q.last_delivery_check<DATE_SUB(NOW(), INTERVAL 15 MINUTE)) AND s.enabled=1 ORDER BY q.id LIMIT 1")->fetch();
    if(!$q)return false;
    $company=(int)$q['company_id'];$db=db();$db->beginTransaction();
    try{
        $s=query('SELECT * FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        if(!$s||(int)$s['revision']!==(int)$q['settings_revision']||!(int)$s['enabled']||($s['last_attempt_at']&&strtotime($s['last_attempt_at'])>time()-5)||query("SELECT id FROM sms_queue WHERE company_id=? AND status='processing' LIMIT 1 FOR UPDATE",[$company])->fetchColumn()){$db->commit();return false;}
        $n=query("UPDATE sms_queue SET last_delivery_check=NOW() WHERE id=? AND company_id=? AND status='accepted' AND (last_delivery_check IS NULL OR last_delivery_check<DATE_SUB(NOW(),INTERVAL 15 MINUTE))",[$q['id'],$company])->rowCount();
        if(!$n){$db->commit();return false;}
        query('UPDATE company_sms_settings SET last_attempt_at=NOW() WHERE company_id=?',[$company]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    try{$creds=sms_credentials_decrypt($company,$s['secret_envelope'],sms_key_decode(config('SMS_ENCRYPTION_KEY')));$r=sms_provider_for($s['provider'])->status($creds,$q['provider_id']);}catch(Throwable $e){return true;}
    // An uncertain delivery lookup is not evidence of a failed send.
    if(in_array($r['status']??'',['delivered','delivery_failed'],true)){
        $db->beginTransaction();
        try{
            if(query("UPDATE sms_queue SET status=?,provider_code=? WHERE id=? AND company_id=? AND status='accepted'",[$r['status'],$r['code']??null,$q['id'],$company])->rowCount())sms_worker_log((int)$q['id'],$r['status'],$r['code']??null);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    return true;
}

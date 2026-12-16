<?php
declare(strict_types=1);
function sms_document_filter(string $status,string $today,?string $from=null,?string $to=null):array {
    if($status==='missing')return ["(r.identity_key IS NULL OR r.expiry_quality='missing')",[]];
    if($status==='invalid')return ["r.expiry_quality='invalid'",[]];
    $valid="r.expiry_quality='valid' AND ";
    if($status==='expired')return [$valid.'r.expiry_date<?',[$today]];
    if($status==='today')return [$valid.'r.expiry_date=?',[$today]];
    if($status==='valid')return [$valid.'r.expiry_date>=?',[$today]];
    if(preg_match('/^next(7|15|30|60|90)$/D',$status,$m))return [$valid.'r.expiry_date BETWEEN ? AND ?',[$today,(new DateTimeImmutable($today))->modify('+'.$m[1].' days')->format('Y-m-d')]];
    if(in_array($status,['range','expired_range'],true)){
        $from=registry_reference_date($from);$to=registry_reference_date($to);
        if(!$from||!$to||$from>$to)throw new RuntimeException('بازه تاریخ نامعتبر است.');
        return [$valid.'r.expiry_date BETWEEN ? AND ?'.($status==='expired_range'?' AND r.expiry_date<?':''),$status==='expired_range'?[$from,$to,$today]:[$from,$to]];
    }
    throw new RuntimeException('وضعیت مدرک نامعتبر است.');
}
function sms_audience_documents(int $company,string $kind,array $input):array {
    require_permission('customers.view');
    $r=sms_document_candidates($company,$kind,$input,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'));
    $history=(string)($input['sms_history']??'all');
    if(!in_array($history,['all','sent','not_sent','delivered'],true))throw new RuntimeException('فیلتر سابقه ارسال نامعتبر است.');
    $recent=sms_document_recent_phones($company,$kind,array_keys($r['audience']));
    foreach($r['audience'] as $phone=>&$v){$v['last_sms']=$recent[$phone]??null;}
    unset($v);
    if($history==='sent'||$history==='not_sent')$r['audience']=array_filter($r['audience'],fn($v)=>$history==='sent'?$v['last_sms']!==null:$v['last_sms']===null);
    if($history==='delivered'){
        $delivered=[];foreach(array_chunk(array_keys($r['audience']),200) as $phones){if(!$phones)continue;foreach(query("SELECT DISTINCT q.mobile FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id AND c.company_id=q.company_id WHERE q.company_id=? AND c.kind=? AND q.status='delivered' AND q.mobile IN (".implode(',',array_fill(0,count($phones),'?')).')',[$company,$kind,...$phones])->fetchAll(PDO::FETCH_COLUMN) as $phone)$delivered[$phone]=true;}
        $r['audience']=array_intersect_key($r['audience'],$delivered);
    }
    return $r;
}
function sms_document_candidates(int $company,string $kind,array $input,string $today):array {
    if(!registry_reference_ready()||$kind==='vehicles')throw new RuntimeException('بانک مدارک آماده نیست.');
    registry_reference_kind($kind);
    [$filter,$args]=sms_document_filter((string)($input['document_status']??'expired'),$today,(string)($input['date_from']??''),(string)($input['date_to']??''));
    $policy=sms_registry_policy($company);[$from,$fromParams]=sms_registry_audience_from($company,$policy);
    $where=['c.company_id=?','('.$filter.')'];$params=[...$fromParams,$kind,$company,...$args];
    $search=trim((string)($input['search']??''));if($search!==''){
        if(mb_strlen($search)>100)throw new RuntimeException('جستجو طولانی است.');
        $s='%'.str_replace(['!','%','_'],['!!','!%','!_'],registry_import_digits($search)).'%';
        $where[]="(CONCAT(COALESCE(g.first_name,c.first_name),' ',COALESCE(g.last_name,c.last_name)) LIKE ? ESCAPE '!' OR c.national_code LIKE ? ESCAPE '!' OR COALESCE(g.mobile,c.mobile) LIKE ? ESCAPE '!' OR r.plate LIKE ? ESCAPE '!')";array_push($params,$s,$s,$s,$s);
    }
    $lines=$input['lines']??[];
    if(!is_array($lines))throw new RuntimeException('خطوط نامعتبرند.');
    [$lineFilter,$lineParams,$shared]=sms_line_filters($lines);
    if($lineFilter!==''){$where[]=$lineFilter;array_push($params,...$lineParams);}
    $rows=query("SELECT c.national_code,COALESCE(NULLIF(g.first_name,''),c.first_name) first_name,COALESCE(NULLIF(g.last_name,''),c.last_name) last_name,COALESCE(NULLIF(g.mobile,''),c.mobile) mobile,c.line_area line_name,c.line_code driver_code,TRIM(g.line_area) registry_line_name,g.line_code registry_line_code,COALESCE(r.plate,g.vehicle_plate) vehicle_plate,r.vehicle_model,r.document_number,r.issue_date,r.expiry_date,r.identity_key,r.expiry_quality FROM ".$from." LEFT JOIN registry_reference_records r ON r.dataset=? AND r.national_code=c.national_code WHERE ".implode(' AND ',$where).' ORDER BY c.national_code,r.identity_key LIMIT '.(SMS_MAX_RECIPIENTS*10+1),$params)->fetchAll();
    if(count($rows)>SMS_MAX_RECIPIENTS*10)throw new RuntimeException('نتایج بیش از محدودهٔ انتخاب است؛ فیلتر را محدود کنید.');
    $groups=[];$errors=[];
    foreach($rows as $i=>$r){
        $r=sms_line_display($r,$shared);
        try{$phone=sms_normalize_phone((string)$r['mobile']);}catch(InvalidArgumentException $e){$errors[]=['row'=>$i+1,'reason'=>'شماره همراه نامعتبر'];continue;}
        $r['mobile']=$phone;$r['driver_name']=trim($r['first_name'].' '.$r['last_name']);$r['document_type']=REGISTRY_REFERENCE_LABELS[$kind];
        $r['document_guard']=['kind'=>$kind,'national_code'=>$r['national_code'],'identity_key'=>$r['identity_key'],'expiry_date'=>$r['expiry_date'],'expiry_quality'=>$r['expiry_quality'],'document_number'=>$r['document_number']];
        if(sms_registry_global($policy))$r['document_guard']['registry_policy']=$policy;
        $r['selection_key']=hash('sha256',json_encode([$phone,$r['national_code'],$r['identity_key'],$r['document_number'],$r['vehicle_plate'],$r['line_name']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $expiry=$r['expiry_date'];$r['issue_date']=$r['issue_date']?jalali_datetime($r['issue_date'],true):'';
        $r['expiry_date']=$expiry?jalali_datetime($expiry,true):'';
        if($expiry){
            $days=(int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($expiry))->format('%r%a');
            $r['remaining_days']=fa_digits(max(0,$days));$r['expired_days']=fa_digits(max(0,-$days));
            $r[$kind.'_expiry']=$r['expiry_date'];
        }
        $r[$kind.'_number']=$r['document_number'];
        $groups[$phone][$r['selection_key']]=$r;
    }
    foreach($groups as $phone=>$options)if(count($options)>20)throw new RuntimeException('برای یک شماره بیش از ۲۰ مدرک پیدا شد؛ فیلتر را محدود کنید.');
    if(count($groups)>SMS_MAX_RECIPIENTS)throw new RuntimeException('نتایج بیش از ۱۰۰۰ شماره است؛ فیلتر را محدود کنید.');
    $choices=$input['document_choice']??[];
    if(!is_array($choices)||count($choices)>SMS_MAX_RECIPIENTS)throw new RuntimeException('انتخاب مدرک نامعتبر است.');
    $out=[];$needsChoice=false;$used=[];
    foreach($groups as $phone=>$options){
        if(count($options)===1&&!isset($choices[$phone])){$out[$phone]=reset($options);continue;}
        if(!isset($choices[$phone])){$needsChoice=true;continue;}
        $key=$choices[$phone];
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!isset($options[$key]))throw new RuntimeException('انتخاب یکی از مدارک منقضی یا نامعتبر است؛ دوباره فهرست را بررسی کنید.');
        $out[$phone]=$options[$key];$used[$phone]=true;
    }
    foreach($choices as $phone=>$key)if(!isset($groups[$phone]))throw new RuntimeException('شماره انتخاب‌شده دیگر در فهرست مجاز نیست.');
    if($needsChoice)return ['audience'=>[],'errors'=>$errors,'selection_required'=>true,'groups'=>$groups];
    if(count($used)!==count($choices))throw new RuntimeException('انتخاب مدرک اضافه یا ناسازگار است.');
    if(!$out)return ['audience'=>[],'errors'=>$errors,'selection_required'=>false,'groups'=>$groups];
    return ['audience'=>$out,'errors'=>$errors,'selection_required'=>false,'groups'=>$groups];
}

/** A renewed/reassigned document or changed recipient invalidates the frozen send. */
function sms_document_guard_current(array $q):bool {
    try{
        if(!registry_reference_ready()||empty($q['document_guard']))return false;
        $g=json_decode($q['document_guard'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($g)||!in_array($g['kind']??'',['taxi_license','operation_license','insurance','inspection'],true))return false;
        if(!sms_worker_registry_scope_current($q))return false;
        $policy=isset($g['registry_policy'])?(string)$g['registry_policy']:'company:default';
        [$from,$fromParams]=sms_registry_audience_from((int)$q['company_id'],$policy);
        $customer=query("SELECT COALESCE(NULLIF(g.mobile,''),c.mobile) mobile FROM ".$from." WHERE c.company_id=? AND c.national_code=?",[...$fromParams,$q['company_id'],$g['national_code']])->fetch();
        if(!$customer||sms_normalize_phone((string)$customer['mobile'])!==$q['mobile'])return false;
        if($g['identity_key']===null)return !query('SELECT 1 FROM registry_reference_records WHERE dataset=? AND national_code=? LIMIT 1',[$g['kind'],$g['national_code']])->fetchColumn();
        $r=query('SELECT national_code,expiry_date,expiry_quality,document_number FROM registry_reference_records WHERE dataset=? AND identity_key=?',[$g['kind'],$g['identity_key']])->fetch();
        return $r&&$r['national_code']===$g['national_code']&&$r['expiry_date']===$g['expiry_date']&&$r['expiry_quality']===$g['expiry_quality']&&$r['document_number']===$g['document_number'];
    }catch(Throwable $e){return false;}
}

/** Tenant-scoped batch lookup; a provider-accepted send is distinct from delivery success. */
function sms_document_recent_phones(int $company,string $kind,array $phones,?string $since=null,bool $includePending=false):array{
    $out=[];$states=$includePending?"('queued','processing','accepted','delivered','unknown','delivery_failed')":"('accepted','delivered','delivery_failed')";
    foreach(array_chunk(array_values(array_unique($phones)),200) as $chunk){
        if(!$chunk)continue;
        $args=[$company,$kind,...$chunk];
        $sql="SELECT q.mobile,MAX(COALESCE(q.finished_at,q.started_at,q.scheduled_at)) last_sms FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id AND c.company_id=q.company_id WHERE q.company_id=? AND c.kind=? AND q.mobile IN (".implode(',',array_fill(0,count($chunk),'?')).") AND q.status IN ".$states;
        if($since!==null){$sql.=' AND COALESCE(q.finished_at,q.started_at,q.scheduled_at)>=?';$args[]=$since;}
        $sql.=' GROUP BY q.mobile';
        foreach(query($sql,$args)->fetchAll() as $row)$out[$row['mobile']]=$row['last_sms'];
    }
    return $out;
}

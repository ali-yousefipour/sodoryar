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
    return sms_document_candidates($company,$kind,$input,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'));
}
function sms_document_candidates(int $company,string $kind,array $input,string $today):array {
    if(!registry_reference_ready()||$kind==='vehicles')throw new RuntimeException('بانک مدارک آماده نیست.');
    registry_reference_kind($kind);
    [$filter,$args]=sms_document_filter((string)($input['document_status']??'expired'),$today,(string)($input['date_from']??''),(string)($input['date_to']??''));
    $where=['c.company_id=?','('.$filter.')'];$params=[$kind,$company,...$args];
    $lines=(array)($input['lines']??[]);
    if($lines){
        $lines=array_values(array_unique(array_filter($lines,fn($v)=>is_string($v)&&trim($v)!==''&&strlen($v)<=720)));
        if(!$lines||count($lines)>100)throw new RuntimeException('خط نامعتبر است.');
        $where[]='c.line_area IN ('.implode(',',array_fill(0,count($lines),'?')).')';array_push($params,...$lines);
    }
    $rows=query("SELECT c.national_code,COALESCE(NULLIF(g.first_name,''),c.first_name) first_name,COALESCE(NULLIF(g.last_name,''),c.last_name) last_name,COALESCE(NULLIF(g.mobile,''),c.mobile) mobile,c.line_area line_name,c.line_code driver_code,COALESCE(r.plate,g.vehicle_plate) vehicle_plate,r.vehicle_model,r.document_number,r.issue_date,r.expiry_date,r.identity_key,r.expiry_quality FROM customers c LEFT JOIN global_drivers g ON g.national_code=c.national_code LEFT JOIN registry_reference_records r ON r.dataset=? AND r.national_code=c.national_code WHERE ".implode(' AND ',$where).' ORDER BY c.id,r.identity_key LIMIT '.(SMS_MAX_RECIPIENTS+1),$params)->fetchAll();
    if(count($rows)>SMS_MAX_RECIPIENTS)throw new RuntimeException('نتایج بیش از ۱۰۰۰ مورد است؛ فیلتر را محدود کنید.');
    $out=[];$errors=[];
    foreach($rows as $i=>$r){
        try{$phone=sms_normalize_phone((string)$r['mobile']);}catch(InvalidArgumentException $e){$errors[]=['row'=>$i+1,'reason'=>'شماره همراه نامعتبر'];continue;}
        $r['mobile']=$phone;$r['driver_name']=trim($r['first_name'].' '.$r['last_name']);$r['document_type']=REGISTRY_REFERENCE_LABELS[$kind];
        $r['document_guard']=['kind'=>$kind,'national_code'=>$r['national_code'],'identity_key'=>$r['identity_key'],'expiry_date'=>$r['expiry_date'],'expiry_quality'=>$r['expiry_quality'],'document_number'=>$r['document_number']];
        $expiry=$r['expiry_date'];$r['issue_date']=$r['issue_date']?jalali_datetime($r['issue_date'],true):'';
        $r['expiry_date']=$expiry?jalali_datetime($expiry,true):'';
        if($expiry){
            $days=(int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($expiry))->format('%r%a');
            $r['remaining_days']=fa_digits(max(0,$days));$r['expired_days']=fa_digits(max(0,-$days));
            $r[$kind.'_expiry']=$r['expiry_date'];
        }
        $r[$kind.'_number']=$r['document_number'];
        if(isset($out[$phone])&&$out[$phone]!==$r)throw new RuntimeException('یک شماره به چند مدرک تعلق دارد. برای جلوگیری از متن اشتباه فیلتر محدودتر انتخاب کنید.');
        $out[$phone]=$r;
    }
    return ['audience'=>$out,'errors'=>$errors];
}

/** A renewed/reassigned document or changed recipient invalidates the frozen send. */
function sms_document_guard_current(array $q):bool {
    try{
        if(!registry_reference_ready()||empty($q['document_guard']))return false;
        $g=json_decode($q['document_guard'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($g)||!in_array($g['kind']??'',['taxi_license','operation_license','insurance','inspection'],true))return false;
        $customer=query("SELECT COALESCE(NULLIF(g.mobile,''),c.mobile) mobile FROM customers c LEFT JOIN global_drivers g ON g.national_code=c.national_code WHERE c.company_id=? AND c.national_code=?",[$q['company_id'],$g['national_code']])->fetch();
        if(!$customer||sms_normalize_phone((string)$customer['mobile'])!==$q['mobile'])return false;
        if($g['identity_key']===null)return !query('SELECT 1 FROM registry_reference_records WHERE dataset=? AND national_code=? LIMIT 1',[$g['kind'],$g['national_code']])->fetchColumn();
        $r=query('SELECT national_code,expiry_date,expiry_quality,document_number FROM registry_reference_records WHERE dataset=? AND identity_key=?',[$g['kind'],$g['identity_key']])->fetch();
        return $r&&$r['national_code']===$g['national_code']&&$r['expiry_date']===$g['expiry_date']&&$r['expiry_quality']===$g['expiry_quality']&&$r['document_number']===$g['document_number'];
    }catch(Throwable $e){return false;}
}

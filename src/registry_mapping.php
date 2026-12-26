<?php
declare(strict_types=1);
function registry_mapping_fields(string $kind):array {
    if($kind==='drivers')return ['national_code'=>'کد ملی','first_name'=>'نام','last_name'=>'نام خانوادگی','mobile'=>'شماره همراه','line_area'=>'خط','line_code'=>'کد خط','vehicle_plate'=>'پلاک خودرو'];
    registry_reference_kind($kind);
    if($kind==='vehicles')return ['national_code'=>'کد ملی بهره‌بردار','vin'=>'VIN','chassis'=>'شماره شاسی','plate'=>'پلاک خودرو','vehicle_model'=>'مدل خودرو','insurance_number'=>'شماره بیمه','insurance_expiry'=>'اعتبار بیمه‌نامه','inspection_number'=>'شماره معاینه فنی','inspection_expiry'=>'اعتبار معاینه فنی'];
    return ['national_code'=>'کد ملی']+($kind==='taxi_license'?[]:['vin'=>'VIN','plate'=>'پلاک خودرو','vehicle_model'=>'مدل خودرو'])+['document_number'=>'شماره مدرک','issue_date'=>'تاریخ صدور','expiry_date'=>'تاریخ انقضا'];
}
function registry_mapping_required(string $kind):array{
    return match($kind){'drivers'=>['national_code','first_name','last_name'],'vehicles'=>['national_code','vin'],'taxi_license'=>['national_code','expiry_date'],default=>['national_code','vin','expiry_date']};
}
function registry_mapping_suggest(string $kind,array $header):array{
    $documentAliases=match($kind){
        'taxi_license'=>['شماره هوشمند','شماره شناسایی تاکسیران'],
        'operation_license'=>['کد بهره‌برداری','کد بهره برداری','شماره بهره‌برداری','شماره بهره برداری'],
        'insurance'=>['شماره بیمه','شماره بیمه نامه','شماره بیمه‌نامه'],
        'inspection'=>['شماره معاینه فنی'],
        default=>['شماره پروانه']
    };
    $expiryAliases=match($kind){
        'insurance'=>['اعتبار بیمه نامه','اعتبار بیمه‌نامه'],
        'inspection'=>['اعتبار معاینه فنی'],
        default=>['تاریخ اعتبار','تاریخ پایان اعتبار']
    };
    $map=[];$aliases=[
        'national_code'=>['کدملی','national_id','owner_national_id','کد/شناسه ملی مالک','کد ملی بهره‌بردار','کد ملی بهره بردار','کد ملی تاکسیران'],
        'last_name'=>['نام‌خانوادگی'],
        'mobile'=>['موبایل','شماره تلفن همراه','تلفن همراه'],
        'line_area'=>['نام خط','محدوده خط'],
        'line_code'=>['کد تاکسیران در خط'],
        'vehicle_plate'=>['شماره پلاک','پلاک'],
        'plate'=>['vehicle_plate','شماره پلاک','پلاک'],
        'chassis'=>['شماره بدنه','شماره شاسی خودرو'],
        'vin'=>['شناسه خودرو','شماره VIN','شماره وین','شماره وین خودرو'],
        'vehicle_model'=>['نوع خودرو','مدل خودرو'],
        'insurance_number'=>['شماره بیمه‌نامه','شماره بیمه نامه'],
        'insurance_expiry'=>['اعتبار بیمه نامه','اعتبار بیمه‌نامه','تاریخ اعتبار بیمه'],
        'inspection_number'=>['شماره معاینه فنی'],
        'inspection_expiry'=>['اعتبار معاینه فنی','تاریخ اعتبار معاینه فنی'],
        'document_number'=>['شماره پروانه','operating_code',...$documentAliases],
        'issue_date'=>['تاریخ شروع','تاریخ آغاز','تاریخ سند'],
        'expiry_date'=>[...$expiryAliases,match($kind){'taxi_license'=>'taxi_lic_expire','operation_license'=>'op_lic_expire','insurance'=>'insurance_expire','inspection'=>'tech_inspection_expire',default=>'expiry_date'}]
    ];
    foreach(registry_mapping_fields($kind) as $field=>$label){
        $candidates=array_map(fn($x)=>mb_strtolower(registry_import_text($x)),[$field,$label,...($aliases[$field]??[])]);
        foreach($header as $i=>$name)if(in_array(mb_strtolower(registry_import_text(ltrim((string)$name,"\xEF\xBB\xBF"))),$candidates,true)){$map[$field]=$i;break;}
    }
    if($kind==='vehicles')foreach($header as $i=>$name)if(in_array(mb_strtolower(registry_import_text(ltrim((string)$name,"\xEF\xBB\xBF"))),['کد ملی بهره‌بردار','کد ملی بهره بردار'],true)){$map['national_code']=$i;break;}
    return $map;
}
function registry_mapping_stage(string $kind,array $upload,string $reference):void{
    require_permission('imports.execute');registry_mapping_fields($kind);
    if(!registry_mapping_staging_ready())throw new RuntimeException('مهاجرت ۰۵۲ لازم است.');
    $prior=$_SESSION['registry_mapping_stage']??null;
    if(is_array($prior)&&is_string($prior['stage_token']??null))query('DELETE FROM registry_import_staging WHERE stage_token=? AND actor_id=? AND company_id<=>?',[$prior['stage_token'],(int)user()['id'],registry_import_context()['company']]);
    unset($_SESSION['registry_mapping_stage']);
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(registry_import_upload_error($upload));
    if(!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('فایل بارگذاری‌شده معتبر نیست.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size)throw new RuntimeException('فایل بارگذاری‌شده خالی است.');
    $ext=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
    if(!in_array($ext,['csv','xlsx'],true))throw new RuntimeException('فقط XLSX یا CSV مجاز است.');
    $date=registry_import_today();
    $header=null;$headerLine=0;$line=0;$dataRows=0;
    foreach($ext==='csv'?registry_import_csv($path):registry_import_xlsx($path) as $row){
        if(++$line>registry_import_row_limit()+1)throw new RuntimeException('فایل بیش از سقف '.registry_import_display_number(registry_import_row_limit()).' ردیف داده دارد. ردیف‌های خالی انتهای فایل را حذف کنید یا سقف REGISTRY_IMPORT_MAX_ROWS را تنظیم کنید.');
        if(count($row)>100)throw new RuntimeException('تعداد ستون‌های فایل بیش از حد مجاز است.');
        foreach($row as $v){$v=(string)$v;if(!preg_match('//u',$v)||strlen($v)>10000)throw new RuntimeException('محتوای سلول نامعتبر یا طولانی است.');}
        if(!array_filter($row,fn($v)=>trim((string)$v)!=='')){if($header!==null&&$line>$headerLine)$dataRows++;continue;}
        if($header===null){$header=array_map(static fn($v)=>registry_import_text(ltrim((string)$v,"\xEF\xBB\xBF")),$row);$headerLine=$line;continue;}
        if($line>$headerLine)$dataRows++;
    }
    if(!$header)throw new RuntimeException('عنوان ستون فایل پیدا نشد.');
    $bytes=file_get_contents($path);if($bytes===false||strlen($bytes)!==$size)throw new RuntimeException('ذخیره موقت امن فایل ناموفق بود.');
    registry_mapping_cleanup_expired();
    $ctx=registry_import_context();$actorVersion=(int)query('SELECT auth_version FROM users WHERE id=?',[$ctx['actor']])->fetchColumn();
    if($actorVersion<1)throw new RuntimeException('نسخه دسترسی کاربر معتبر نیست.');
    $token=bin2hex(random_bytes(24));$fileHash=hash('sha256',$bytes);$db=db();$db->beginTransaction();
    try{
        query('DELETE FROM registry_import_staging WHERE dataset=? AND actor_id=? AND company_id<=>? AND status IN (\'mapping\',\'preview\')',[$kind,$ctx['actor'],$ctx['company']]);
        $active=(int)query('SELECT COUNT(*) FROM registry_import_staging WHERE actor_id=? AND company_id<=>? AND status IN (\'mapping\',\'preview\') AND expires_at>NOW()',[$ctx['actor'],$ctx['company']])->fetchColumn();
        if($active>=4)throw new RuntimeException('تعداد پیش‌نمایش‌های فعال بیش از حد مجاز است.');
        query('INSERT INTO registry_import_staging(stage_token,dataset,company_id,actor_id,actor_auth_version,reference_date,file_hash,file_extension,header_line,source_rows,header_json,source_file,status,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,\'mapping\',DATE_ADD(NOW(),INTERVAL 15 MINUTE))',[$token,$kind,$ctx['company'],$ctx['actor'],$actorVersion,$date,$fileHash,$ext,$headerLine,$dataRows,json_encode($header,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$bytes]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    $_SESSION['registry_mapping_stage']=['stage_token'=>$token,'kind'=>$kind,'context'=>$ctx,'token'=>$token,'expires'=>time()+900];
}
function registry_mapping_staging_ready():bool{
    try{query('SELECT 1 FROM registry_import_staging LIMIT 0');return true;}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function registry_mapping_cleanup_expired():void{
    if(registry_mapping_staging_ready())query("DELETE FROM registry_import_staging WHERE status IN ('mapping','preview','queued') AND expires_at<NOW() ORDER BY expires_at LIMIT 500");
}
function registry_mapping_current(string $kind):?array{
    $s=$_SESSION['registry_mapping_stage']??null;
    if(!$s||($s['kind']??null)!==$kind||($s['expires']??0)<time())return null;
    $ctx=registry_import_context();if(($s['context']??null)!==$ctx){unset($_SESSION['registry_mapping_stage']);return null;}
    $r=query('SELECT dataset,company_id,actor_id,actor_auth_version,reference_date,file_hash,file_extension,header_line,source_rows,header_json,expires_at FROM registry_import_staging WHERE stage_token=? AND status=\'mapping\' AND company_id<=>? AND actor_id=? AND expires_at>NOW()',[$s['stage_token']??'',$ctx['company'],$ctx['actor']])->fetch();
    $version=(int)query('SELECT auth_version FROM users WHERE id=?',[$ctx['actor']])->fetchColumn();
    if(!$r||$r['dataset']!==$kind||(int)$r['actor_auth_version']!==$version){unset($_SESSION['registry_mapping_stage']);return null;}
    $header=json_decode($r['header_json'],true,16,JSON_THROW_ON_ERROR);if(!is_array($header)){unset($_SESSION['registry_mapping_stage']);return null;}
    return ['stage_token'=>$s['stage_token'],'kind'=>$kind,'context'=>$ctx,'token'=>$s['token'],'header'=>$header,'header_line'=>(int)$r['header_line'],'source_rows'=>(int)$r['source_rows'],'reference'=>$r['reference_date'],'file_hash'=>$r['file_hash'],'file_extension'=>$r['file_extension'],'expires'=>strtotime($r['expires_at'])];
}
function registry_mapping_rows(string $kind,array $stage,array $map):Generator {
    $fields=registry_mapping_fields($kind);$required=registry_mapping_required($kind);$indices=[];
    foreach($fields as $field=>$label){
        $v=$map[$field]??'';
        if($v===''){if(in_array($field,$required,true))throw new RuntimeException('ستون الزامی تعیین نشده: '.$label);continue;}
        if((!is_string($v)&&!is_int($v))||!preg_match('/^[0-9]{1,3}$/D',(string)$v)||!array_key_exists((int)$v,$stage['header']))throw new RuntimeException('ستون انتخابی نامعتبر است.');
        if(in_array((int)$v,$indices,true))throw new RuntimeException('هر ستون فقط برای یک فیلد مجاز است.');
        $indices[$field]=(int)$v;
    }
    if(isset($stage['rows'])){
        for($i=1;$i<(int)($stage['header_line']??1);$i++)yield [];
        yield array_keys($indices);
        foreach($stage['rows'] as $r){$out=[];foreach($indices as $i)$out[]=$r[$i]??'';yield $out;}
        return;
    }
    $bytes=query('SELECT source_file FROM registry_import_staging WHERE stage_token=? AND dataset=? AND company_id<=>? AND actor_id=? AND status=\'mapping\' AND expires_at>NOW()',[$stage['stage_token'],$kind,$stage['context']['company'],$stage['context']['actor']])->fetchColumn();
    if(!is_string($bytes)||$bytes==='')throw new RuntimeException('فایل موقت ایمپورت یافت نشد یا منقضی شده است.');
    $path=tempnam(sys_get_temp_dir(),'sy-stage-');if($path===false)throw new RuntimeException('فضای موقت ایمپورت در دسترس نیست.');
    @chmod($path,0600);if(file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes)){@unlink($path);throw new RuntimeException('خواندن فایل موقت ایمپورت ناموفق بود.');}
    try{
        $input=$stage['file_extension']==='xlsx'?registry_import_xlsx($path):registry_import_csv($path);$line=0;$headerLine=(int)$stage['header_line'];
        foreach($input as $r){$line++;if($line<$headerLine){yield [];continue;}if($line===$headerLine){yield array_keys($indices);continue;}
            if(count($r)>100)throw new RuntimeException('تعداد ستون فایل بیش از حد مجاز است.');
            if(!array_filter($r,static fn($v)=>trim((string)$v)!=='')){yield [];continue;}
            foreach($r as $v){$v=(string)$v;if(strlen($v)>10000||!preg_match('//u',$v))throw new RuntimeException('محتوای سلول نامعتبر یا طولانی است.');}
            $out=[];foreach($indices as $i)$out[]=$r[$i]??'';yield $out;
        }
    }finally{@unlink($path);}
}
function registry_mapping_confirm(string $kind,array $input):array{
    require_permission('imports.execute');$s=registry_mapping_current($kind);
    if(!$s||!hash_equals($s['token'],(string)($input['mapping_token']??''))||!is_array($input['mapping']??null))throw new RuntimeException('مرحله تطبیق معتبر نیست.');
    $rows=registry_mapping_rows($kind,$s,$input['mapping']);
    $p=match($kind){'drivers'=>registry_import_preview_rows($rows,$s['reference'],$s['file_hash']),'vehicles'=>registry_reference_vehicle_bundle_preview($rows,$s['reference'],$s['file_hash']),default=>registry_reference_preview_rows($kind,$rows,$s['reference'],$s['file_hash'])};
    $p['kind']=$kind;$json=json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if(!query('UPDATE registry_import_staging SET preview_data=?,source_file=NULL,status=\'preview\',expires_at=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE stage_token=? AND dataset=? AND actor_id=? AND company_id<=>? AND status=\'mapping\'',[$json,$s['stage_token'],$kind,$s['context']['actor'],$s['context']['company']])->rowCount())throw new RuntimeException('مرحله تطبیق منقضی شده است.');
    unset($_SESSION['registry_mapping_stage']);
    return ['stage_token'=>$s['stage_token'],'kind'=>$kind,'token'=>$p['token'],'context'=>$p['context'],'expires'=>$p['expires']];
}
/** Resolve the known report layout automatically; fixed-layout imports never ask users to map columns. */
function registry_mapping_auto_confirm(string $kind):array{
    $stage=registry_mapping_current($kind);
    if(!$stage)throw new RuntimeException('مرحله پردازش فایل منقضی شده است؛ فایل را دوباره بارگذاری کنید.');
    $map=registry_mapping_suggest($kind,$stage['header']);
    $missing=array_values(array_filter(registry_mapping_required($kind),static fn($field)=>!array_key_exists($field,$map)));
    if($missing){
        $labels=registry_mapping_fields($kind);
        throw new RuntimeException('ساختار ثابت فایل با گزارش مورد انتظار تطبیق ندارد. ستون‌های پیدا نشده: '.implode('،',array_map(static fn($field)=>$labels[$field]??$field,$missing)).'. فایل گزارش اصلی را بارگذاری کنید.');
    }
    if(count(array_unique(array_values($map)))!==count($map))throw new RuntimeException('ساختار ستون‌های فایل با قالب ثابت تطبیق ندارد؛ فایل گزارش اصلی را بارگذاری کنید.');
    return registry_mapping_confirm($kind,['mapping_token'=>$stage['token'],'mapping'=>$map]);
}
function registry_mapping_preview_current(?array $ref,string $kind):?array{
    if(!$ref||($ref['kind']??null)!==$kind||!is_string($ref['stage_token']??null)||!preg_match('/^[a-f0-9]{48}$/D',$ref['stage_token'])||!is_string($ref['token']??null)||!preg_match('/^[a-f0-9]{48}$/D',$ref['token'])||($ref['expires']??0)<time())return null;
    $ctx=registry_import_context();if(($ref['context']??null)!==$ctx)return null;
    $r=query('SELECT preview_data,actor_auth_version FROM registry_import_staging WHERE stage_token=? AND dataset=? AND actor_id=? AND company_id<=>? AND status=\'preview\' AND expires_at>NOW()',[$ref['stage_token'],$kind,$ctx['actor'],$ctx['company']])->fetch();
    $version=(int)query('SELECT auth_version FROM users WHERE id=?',[$ctx['actor']])->fetchColumn();
    if(!$r||(int)$r['actor_auth_version']!==$version||!is_string($r['preview_data']))return null;
    try{$p=json_decode($r['preview_data'],true,64,JSON_THROW_ON_ERROR);}catch(Throwable){return null;}
    if(!is_array($p)||!isset($p['token'],$p['context'],$p['expires'])||!hash_equals((string)$p['token'],$ref['token'])||$p['context']!==$ctx||$p['expires']<time())return null;
    $p['stage_token']=$ref['stage_token'];return $p;
}
function registry_mapping_preview_delete(array $p):void{
    $token=$p['stage_token']??null;if(!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))return;
    query('DELETE FROM registry_import_staging WHERE stage_token=? AND actor_id=? AND company_id<=>? AND status=\'preview\'',[$token,(int)user()['id'],registry_import_context()['company']]);
}
function registry_mapping_cancel_current():void{
    $ctx=registry_import_context();$tokens=[];
    foreach(['registry_mapping_stage','registry_import_preview','registry_reference_preview'] as $key){$r=$_SESSION[$key]??null;if(is_array($r)&&is_string($r['stage_token']??null))$tokens[]=$r['stage_token'];unset($_SESSION[$key]);}
    foreach(array_unique($tokens) as $token)if(preg_match('/^[a-f0-9]{48}$/D',$token))query('DELETE FROM registry_import_staging WHERE stage_token=? AND actor_id=? AND company_id<=>?',[$token,$ctx['actor'],$ctx['company']]);
}
function registry_mapping_panel(string $kind):bool{
    $s=registry_mapping_current($kind);if(!$s)return false;
    $suggest=registry_mapping_suggest($kind,$s['header']);$required=registry_mapping_required($kind);
    $hint=$kind==='vehicles'?'برای خودرو، بیمه و معاینه فنی همین نگاشت مشترک استفاده می‌شود؛ مقصد جداگانه‌ای انتخاب نمی‌کنید.':'ستون‌های ستاره‌دار الزامی‌اند؛ نگاشت خودکار را مرور کنید.';
    echo '<section class="card sy-import-mapping"><div class="sy-import-mapping__summary"><span class="sy-import-mapping__icon" aria-hidden="true">✓</span><div><h2>۲. تطبیق ستون‌های فایل</h2><p>'.e(fa_digits($s['source_rows']??count($s['rows']??[]))).' ردیف شناسایی شد. '.$hint.'</p></div></div><form method="post" class="form-grid" data-import-count="'.(int)($s['source_rows']??count($s['rows']??[])).'" data-import-action="mapping">'.csrf_field().'<input type="hidden" name="action" value="map_columns"><input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="mapping_token" value="'.e($s['token']).'">';
    foreach(registry_mapping_fields($kind) as $field=>$label){
        $must=in_array($field,$required,true);echo '<label>'.e($label).($must?' *':'').'<select name="mapping['.e($field).']" '.($must?'required':'').'><option value="">انتخاب نشده</option>';
        foreach($s['header'] as $i=>$h)echo '<option value="'.(int)$i.'" '.(isset($suggest[$field])&&$suggest[$field]===$i?'selected':'').'>'.e(fa_digits($i+1).' — '.mb_substr((string)$h,0,100)).'</option>';
        echo '</select></label>';
    }
    echo '<div class="wide"><button class="sy-import-action-submit" name="action" value="map_columns">۳. اعتبارسنجی و پیش‌نمایش تغییرات</button> <button name="action" value="cancel" formnovalidate>انصراف</button></div><div class="sy-import-loader" data-import-loader hidden role="status" aria-live="polite"><span class="sy-import-loader__spinner" aria-hidden="true"></span><div><strong data-import-loader-title>در حال اعتبارسنجی ردیف‌ها</strong><small data-import-loader-detail></small><progress aria-label="در حال پردازش اطلاعات"></progress></div></div></form></section>';
    return true;
}

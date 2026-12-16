<?php
declare(strict_types=1);
function registry_mapping_fields(string $kind):array {
    if($kind==='drivers')return ['national_code'=>'کد ملی','first_name'=>'نام','last_name'=>'نام خانوادگی','mobile'=>'شماره همراه','line_area'=>'خط','line_code'=>'کد خط','vehicle_plate'=>'پلاک خودرو'];
    registry_reference_kind($kind);
    if($kind==='vehicles')return ['national_code'=>'کد ملی','vin'=>'VIN','chassis'=>'شماره شاسی','plate'=>'پلاک خودرو','vehicle_model'=>'مدل خودرو'];
    return ['national_code'=>'کد ملی']+($kind==='taxi_license'?[]:['vin'=>'VIN','plate'=>'پلاک خودرو','vehicle_model'=>'مدل خودرو'])+['document_number'=>'شماره مدرک','issue_date'=>'تاریخ صدور','expiry_date'=>'تاریخ انقضا'];
}
function registry_mapping_required(string $kind):array{
    return match($kind){'drivers'=>['national_code','first_name','last_name'],'vehicles'=>['national_code','vin'],'taxi_license'=>['national_code','expiry_date'],default=>['national_code','vin','expiry_date']};
}
function registry_mapping_suggest(string $kind,array $header):array{
    $map=[];$aliases=['national_code'=>['کدملی','national_id','owner_national_id','کد ملی مالک','کد ملی تاکسیران'],'last_name'=>['نام‌خانوادگی'],'mobile'=>['موبایل','شماره تلفن همراه','تلفن همراه'],'line_area'=>['نام خط','محدوده خط'],'line_code'=>['کد تاکسیران در خط'],'vehicle_plate'=>['شماره پلاک','پلاک'],'plate'=>['vehicle_plate','شماره پلاک','پلاک'],'vin'=>['شناسه خودرو','شماره VIN'],'document_number'=>['شماره پروانه','شماره بیمه نامه','شماره معاینه فنی','operating_code','شماره شناسایی تاکسیران'],'expiry_date'=>['تاریخ اعتبار','تاریخ پایان اعتبار',match($kind){'taxi_license'=>'taxi_lic_expire','operation_license'=>'op_lic_expire','insurance'=>'insurance_expire','inspection'=>'tech_inspection_expire',default=>'expiry_date'}]];
    foreach(registry_mapping_fields($kind) as $field=>$label){
        $candidates=array_map(fn($x)=>mb_strtolower(registry_import_text($x)),[$field,$label,...($aliases[$field]??[])]);
        foreach($header as $i=>$name)if(in_array(mb_strtolower(registry_import_text(ltrim((string)$name,"\xEF\xBB\xBF"))),$candidates,true)){$map[$field]=$i;break;}
    }
    return $map;
}
function registry_mapping_stage(string $kind,array $upload,string $reference):void{
    require_permission('imports.execute');registry_mapping_fields($kind);
    unset($_SESSION['registry_mapping_stage']);
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('بارگذاری فایل ناموفق است.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size||$size>REGISTRY_IMPORT_MAX_BYTES)throw new RuntimeException('حداکثر حجم فایل ۵ مگابایت است.');
    $ext=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
    if(!in_array($ext,['csv','xlsx'],true))throw new RuntimeException('فقط XLSX یا CSV مجاز است.');
    $date=registry_import_reference($reference);
    $rows=[];$header=null;$headerLine=0;$bytes=0;$line=0;
    foreach($ext==='csv'?registry_import_csv($path):registry_import_xlsx($path) as $row){
        if(++$line>registry_import_row_limit()+1||count($row)>100)throw new RuntimeException('تعداد ردیف یا ستون بیش از حد مجاز است.');
        // Preserve blank physical rows after the header so error exports retain source row numbers.
        if(!array_filter($row,fn($v)=>trim((string)$v)!=='')){if($header!==null)$rows[]=[];continue;}
        foreach($row as $v){if(!preg_match('//u',(string)$v)||strlen((string)$v)>10000)throw new RuntimeException('محتوای سلول نامعتبر یا طولانی است.');$bytes+=strlen((string)$v)+16;}
        if($bytes>8388608)throw new RuntimeException('حجم داده بازشده بیش از ظرفیت پیش‌نمایش است.');
        if($header===null){$header=$row;$headerLine=$line;}else $rows[]=$row;
    }
    if(!$header||!$rows)throw new RuntimeException('عنوان ستون یا داده‌ای یافت نشد.');
    $_SESSION['registry_mapping_stage']=['kind'=>$kind,'header'=>$header,'header_line'=>$headerLine,'rows'=>$rows,'reference'=>$date,'file_hash'=>hash_file('sha256',$path),'context'=>registry_import_context(),'token'=>bin2hex(random_bytes(24)),'expires'=>time()+900];
}
function registry_mapping_current(string $kind):?array{
    $s=$_SESSION['registry_mapping_stage']??null;
    if(!$s)return null;
    if($s['context']!==registry_import_context()||$s['expires']<time()){unset($_SESSION['registry_mapping_stage']);return null;}
    return $s['kind']===$kind?$s:null;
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
    for($i=1;$i<(int)($stage['header_line']??1);$i++)yield [];
    yield array_keys($indices);
    foreach($stage['rows'] as $r){$out=[];foreach($indices as $i)$out[]=$r[$i]??'';yield $out;}
}
function registry_mapping_confirm(string $kind,array $input):array{
    require_permission('imports.execute');$s=registry_mapping_current($kind);
    if(!$s||!hash_equals($s['token'],(string)($input['mapping_token']??''))||!is_array($input['mapping']??null))throw new RuntimeException('مرحله تطبیق معتبر نیست.');
    $rows=registry_mapping_rows($kind,$s,$input['mapping']);
    $p=$kind==='drivers'?registry_import_preview_rows($rows,$s['reference'],$s['file_hash']):registry_reference_preview_rows($kind,$rows,$s['reference'],$s['file_hash']);
    unset($_SESSION['registry_mapping_stage']);
    return $p;
}
function registry_mapping_panel(string $kind):bool{
    $s=registry_mapping_current($kind);if(!$s)return false;
    $suggest=registry_mapping_suggest($kind,$s['header']);$required=registry_mapping_required($kind);
    echo '<section class="card"><h2>۲. تطبیق ستون‌های فایل</h2><p>تعداد ردیف: '.e(fa_digits(count($s['rows']))).' — ستون‌های ستاره‌دار الزامی‌اند. انتخاب‌ها را قبل از اعتبارسنجی بررسی کنید.</p><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="mapping_token" value="'.e($s['token']).'">';
    foreach(registry_mapping_fields($kind) as $field=>$label){
        $must=in_array($field,$required,true);echo '<label>'.e($label).($must?' *':'').'<select name="mapping['.e($field).']" '.($must?'required':'').'><option value="">انتخاب نشده</option>';
        foreach($s['header'] as $i=>$h)echo '<option value="'.(int)$i.'" '.(isset($suggest[$field])&&$suggest[$field]===$i?'selected':'').'>'.e(fa_digits($i+1).' — '.mb_substr((string)$h,0,100)).'</option>';
        echo '</select></label>';
    }
    echo '<div class="wide"><button name="action" value="map_columns">۳. اعتبارسنجی و پیش‌نمایش تغییرات</button> <button name="action" value="cancel" formnovalidate>انصراف</button></div></form></section>';
    return true;
}

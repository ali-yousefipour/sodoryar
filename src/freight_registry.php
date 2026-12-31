<?php
declare(strict_types=1);

const FREIGHT_REPORTS=[
 'activity_license'=>['title'=>'گزارش پروانه فعالیت','fields'=>['source_id'=>'شناسه','special_license_type'=>'نوع مجوز ویژه','license_type'=>'نوع مجوز'],'required'=>['source_id']],
 'occupation_license'=>['title'=>'گزارش پروانه اشتغال','fields'=>['source_id'=>'شناسه','broker_company'=>'شرکت کارگزار','owner_name'=>'مالک حقیقی'],'required'=>['source_id']],
 'company_license'=>['title'=>'گزارش پروانه بهره‌برداری','fields'=>['source_id'=>'شناسه','ceo'=>'مدیر عامل','company_name'=>'شرکت'],'required'=>['source_id']],
 'time_location'=>['title'=>'گزارش زمانی مکانی','fields'=>['source_id'=>'شناسه','broker_company'=>'شرکت کارگزار','fleet_id'=>'شناسه ناوگان'],'required'=>['source_id']],
];

function freight_registry_ready():bool {
    static $ready=null;
    if($ready===null){try{query('SELECT 1 FROM freight_registry_records LIMIT 0');query('SELECT 1 FROM freight_registry_import_jobs LIMIT 0');$ready=true;}catch(PDOException $e){if($e->getCode()==='42S02')$ready=false;else throw $e;}}
    return $ready;
}
function freight_financial_ready():bool {
    static $ready=null;if($ready===null){$ready=true;foreach(['customers','services','invoices','commissions'] as $table){if(!(bool)query("SHOW COLUMNS FROM ".$table." LIKE 'driver_type'")->fetch()){$ready=false;break;}}}return $ready;
}
function freight_workflows_enabled(int $tenant):bool {
    if(!freight_financial_ready())return false;
    $setting=query("SELECT setting_value FROM app_settings WHERE company_id=? AND setting_key='freight_workflows_enabled'",[$tenant])->fetchColumn();
    return $setting===false || $setting===null || (string)$setting==='1';
}
function freight_driver_type(mixed $value,int $tenant):string {
    if(!is_string($value)||!in_array($value,['taxi','freight'],true))throw new RuntimeException('نوع فعالیت راننده معتبر نیست.');
    if(!freight_financial_ready())throw new RuntimeException('ابتدا migration شماره ۰۶۴ را اجرا کنید.');
    if($value==='freight'&&!freight_workflows_enabled($tenant))throw new RuntimeException('مدیر شرکت باید ابتدا گردش مستقل رانندگان حمل بار را فعال کند.');
    return $value;
}
function register_freight_customer(int $tenant,string $nationalCode,array $fields):int {
    $code=ascii_digits(trim($nationalCode));if(!preg_match('/^[0-9]{10}$/D',$code))throw new RuntimeException('کد ملی راننده بار باید ده‌رقمی باشد.');
    $existing=query('SELECT id,driver_type FROM customers WHERE company_id=? AND national_code=? FOR UPDATE',[$tenant,$code])->fetch();
    if($existing){if(($existing['driver_type']??'taxi')!=='freight')throw new RuntimeException('این کد ملی در شرکت به‌عنوان تاکسیران ثبت شده است و نمی‌تواند فاکتور حمل بار بگیرد.');return (int)$existing['id'];}
    $first=trim((string)($fields['first_name']??''));$last=trim((string)($fields['last_name']??''));$mobile=ascii_digits(trim((string)($fields['mobile']??'')));
    if($first===''||$last===''||mb_strlen($first)>100||mb_strlen($last)>100||($mobile!==''&&!preg_match('/^09[0-9]{9}$/D',$mobile)))throw new RuntimeException('نام و نام خانوادگی و در صورت ورود، همراه معتبر رانندهٔ بار لازم است.');
    query("INSERT INTO customers(company_id,national_code,driver_type,first_name,last_name,mobile) VALUES(?,?,'freight',?,?,?)",[$tenant,$code,$first,$last,$mobile?:null]);
    audit('freight.driver.create','source=invoice',$tenant);return (int)db()->lastInsertId();
}
function freight_registry_header_key(string $value):string {
    $value=mb_strtolower(registry_import_text(ltrim($value,"\xEF\xBB\xBF")));
    $value=str_replace(["\u{200c}","\u{200f}","\u{0640}"],'',$value);
    return preg_replace('/[\\s_\\-:：،,()（）\\[\\]{}]+/u','',$value)??$value;
}
function freight_registry_parse(string $dataset,iterable $source):array {
    if(!isset(FREIGHT_REPORTS[$dataset]))throw new RuntimeException('نوع گزارش حمل بار معتبر نیست.');
    $aliases=[
        'source_id'=>['شناسه','شناسه پروانه','شناسه پروانه فعالیت','شماره پروانه','شماره پروانه فعالیت','کد پروانه','کد پروانه فعالیت','شناسه رکورد','id'],
        'special_license_type'=>['نوع مجوز ویژه','نوع پروانه ویژه','نوع مجوز خاص'],
        'license_type'=>['نوع مجوز','نوع پروانه','عنوان مجوز','نوع فعالیت'],
        'broker_company'=>['شرکت کارگزار','نام شرکت کارگزار','کارگزار'],
        'owner_name'=>['مالک حقیقی','نام مالک','نام مالک حقیقی'],
        'ceo'=>['مدیر عامل','مدیرعامل','نام مدیرعامل'],
        'company_name'=>['شرکت','نام شرکت','نام شرکت حمل و نقل'],
        'fleet_id'=>['شناسه ناوگان','کد ناوگان','شماره ناوگان']
    ];
    $headers=null;$map=[];$rows=[];$seen=[];$duplicates=0;$line=0;
    foreach($source as $row){if(++$line>10001)throw new RuntimeException('فایل گزارش بیش از ۱۰٬۰۰۰ ردیف دارد.');if(!is_array($row)||count($row)>100)throw new RuntimeException('ساختار ردیف فایل معتبر نیست.');if(!array_filter($row,static fn($v)=>trim((string)$v)!==''))continue;
        if($headers===null){$headers=array_map(static fn($v)=>freight_registry_header_key((string)$v),$row);foreach(FREIGHT_REPORTS[$dataset]['fields'] as $field=>$label){$candidates=array_map(static fn($v)=>freight_registry_header_key((string)$v),[$field,$label,...($aliases[$field]??[])]);foreach($headers as $i=>$header)if(in_array($header,$candidates,true)){$map[$field]=$i;break;}}foreach(FREIGHT_REPORTS[$dataset]['required'] as $required)if(!isset($map[$required]))throw new RuntimeException('ستون الزامی «'.FREIGHT_REPORTS[$dataset]['fields'][$required].'» پیدا نشد.');continue;}
        $record=[];foreach($map as $field=>$i){$value=registry_import_text((string)($row[$i]??''));$max=$field==='source_id'?80:200;if(mb_strlen($value)>$max||preg_match('/[\x00-\x1f\x7f]/u',$value))throw new RuntimeException('مقدار ردیف '.fa_digits((string)$line).' طولانی یا نامعتبر است.');if($value!=='')$record[$field]=$value;}
        $key=registry_import_digits(trim((string)($record['source_id']??'')));if(!preg_match('/^[A-Za-z0-9._\/-]{1,80}$/D',$key))throw new RuntimeException('شناسهٔ ردیف '.fa_digits((string)$line).' معتبر نیست.');$record['source_id']=$key;
        if(isset($seen[$key])){$duplicates++;$rows[$seen[$key]]=$record;}else{$seen[$key]=count($rows);$rows[]=$record;}
    }
    if($headers===null)throw new RuntimeException('عنوان ستون‌های فایل پیدا نشد.');if(!$rows)throw new RuntimeException('این فایل ردیف داده ندارد؛ هیچ اطلاعاتی ثبت نشد.');
    return ['rows'=>$rows,'duplicates'=>$duplicates,'processed'=>$line-1,'file_hash'=>''];
}
function freight_registry_import(string $dataset,array $upload,int $tenant,int $actor):array {
    require_permission('imports.execute');if(!freight_registry_ready())throw new RuntimeException('ابتدا migration ۰۶۴ را اجرا کنید.');
    if(!isset(FREIGHT_REPORTS[$dataset]))throw new RuntimeException('نوع گزارش حمل بار معتبر نیست.');
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException(registry_import_upload_error($upload));
    $path=(string)$upload['tmp_name'];$size=filesize($path);if(!$size||$size>20*1024*1024)throw new RuntimeException('فایل خالی یا بزرگ‌تر از ۲۰ مگابایت است.');
    $ext=strtolower(pathinfo((string)($upload['name']??''),PATHINFO_EXTENSION));if(!in_array($ext,['xlsx','csv'],true))throw new RuntimeException('فقط فایل XLSX یا CSV مجاز است.');
    $hash=hash_file('sha256',$path);if(!is_string($hash))throw new RuntimeException('اثر انگشت فایل قابل محاسبه نیست.');
    $parsed=freight_registry_parse($dataset,$ext==='xlsx'?registry_import_xlsx($path):registry_import_csv($path));
    $db=db();$db->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        if(query('SELECT id FROM freight_registry_import_jobs WHERE company_id=? AND dataset=? AND file_hash=?',[$tenant,$dataset,$hash])->fetchColumn())throw new RuntimeException('این فایل قبلاً برای همین گزارش ثبت شده است.');
        query('INSERT INTO freight_registry_import_jobs(company_id,actor_id,dataset,file_hash,processed_count,duplicate_count) VALUES(?,?,?,?,?,?)',[$tenant,$actor,$dataset,$hash,count($parsed['rows']),$parsed['duplicates']]);$job=(int)db()->lastInsertId();
        foreach($parsed['rows'] as $row)query('INSERT INTO freight_registry_records(company_id,dataset,source_record_id,record_json,import_job_id) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE record_json=VALUES(record_json),import_job_id=VALUES(import_job_id),reference_date=CURRENT_TIMESTAMP',[$tenant,$dataset,$row['source_id'],json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$job]);
        audit('freight.registry.import',json_encode(['dataset'=>$dataset,'job_id'=>$job,'processed'=>count($parsed['rows']),'duplicate_count'=>$parsed['duplicates']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$tenant);$db->commit();
        return ['job_id'=>$job,'processed'=>count($parsed['rows']),'duplicates'=>$parsed['duplicates']];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function render_freight_registry(int $tenant):void {
    require_permission('imports.view');if(!freight_registry_ready()){echo '<section class="card"><h1>رانندگان و پروانه‌های حمل‌ونقل بار</h1><p class="alert error">برای فعال‌شدن این بخش، migration شماره ۰۶۴ لازم است.</p></section>';return;}
    echo '<div class="heading"><div><h1>رانندگان و پروانه‌های حمل‌ونقل بار</h1><p class="muted">فهرست‌های مجوز بار جدا از بانک مرکزی تاکسیرانان نگهداری می‌شوند.</p></div></div><section class="card"><h2>ورود گزارش اکسل</h2><p>هر گزارش را در ردیف جداگانه وارد کنید. شناسهٔ هر مجوز در همان نوع گزارش باید یکتا باشد؛ واردکردن دوبارهٔ یک فایل رد می‌شود.</p><div class="form-grid">';
    foreach(FREIGHT_REPORTS as $kind=>$report){echo '<form method="post" enctype="multipart/form-data" class="stack">'.csrf_field().'<input type="hidden" name="action" value="freight_import"><input type="hidden" name="dataset" value="'.e($kind).'"><strong>'.e($report['title']).'</strong><small>ستون‌های مورد انتظار: '.e(implode('، ',array_values($report['fields']))).'</small><label>فایل XLSX یا CSV<input type="file" name="freight_file" accept=".xlsx,.csv" required></label><button>بررسی و ثبت گزارش</button></form>';}
    echo '</div></section>';
    $rows=query('SELECT j.id,j.dataset,j.processed_count,j.duplicate_count,j.created_at,u.full_name FROM freight_registry_import_jobs j JOIN users u ON u.id=j.actor_id AND u.company_id=j.company_id WHERE j.company_id=? ORDER BY j.id DESC LIMIT 50',[$tenant])->fetchAll();
    if($rows){echo '<section class="card"><h2>سوابق ورود گزارش‌ها</h2><div class="table-wrap"><table><thead><tr><th>گزارش</th><th>کاربر</th><th>زمان</th><th>ردیف</th><th>تکراری داخل فایل</th></tr></thead><tbody>';foreach($rows as $row)echo '<tr><td>'.e(FREIGHT_REPORTS[$row['dataset']]['title']).'</td><td>'.e($row['full_name']).'</td><td>'.e(jalali_datetime($row['created_at'])).'</td><td>'.e(fa_digits($row['processed_count'])).'</td><td>'.e(fa_digits($row['duplicate_count'])).'</td></tr>';echo '</tbody></table></div></section>';}
}
function freight_registry_post(string $action,int $tenant):never {
    if($action!=='freight_import')throw new RuntimeException('عملیات گزارش حمل بار معتبر نیست.');
    $dataset=is_string($_POST['dataset']??null)?$_POST['dataset']:'';$result=freight_registry_import($dataset,$_FILES['freight_file']??[], $tenant,(int)user()['id']);
    redirect('freight_registry','گزارش '.FREIGHT_REPORTS[$dataset]['title'].' ثبت شد؛ '.fa_digits((string)$result['processed']).' ردیف پردازش شد.');
}

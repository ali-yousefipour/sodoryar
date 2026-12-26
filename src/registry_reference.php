<?php
declare(strict_types=1);
const REGISTRY_REFERENCE_LABELS=['vehicles'=>'خودروها','taxi_license'=>'پروانه تاکسیرانی','operation_license'=>'پروانه بهره‌برداری','insurance'=>'بیمه','inspection'=>'معاینه فنی'];
const REGISTRY_REFERENCE_FIELDS=['national_code','vin','chassis','plate','vehicle_model','document_number','issue_date','expiry_date','expiry_quality','expiry_raw'];
function registry_reference_ready():bool {
    if(!registry_import_ready())return false;
    try{query('SELECT 1 FROM registry_reference_records LIMIT 0');query('SELECT 1 FROM registry_reference_changes LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function registry_reference_kind(string $kind):string {
    if(!isset(REGISTRY_REFERENCE_LABELS[$kind]))throw new RuntimeException('نوع اطلاعات نامعتبر است.');
    return $kind;
}
function registry_reference_date(mixed $raw):?string {
    $v=registry_import_digits(trim((string)$raw));
    if($v==='')return null;
    if(preg_match('/^[0-9]{5}$/D',$v)&&(int)$v>=25569&&(int)$v<=73050)return (new DateTimeImmutable('1899-12-30'))->modify('+'.(int)$v.' days')->format('Y-m-d');
    if(preg_match('/^1[34]\d{2}[\/-]/D',$v)){try{$v=jalali_to_gregorian_date($v);}catch(RuntimeException $e){throw new InvalidArgumentException('تاریخ شمسی نامعتبر',0,$e);}}
    $v=str_replace('/','-',$v);
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v))throw new InvalidArgumentException('تاریخ نامعتبر');
    [$y,$m,$d]=array_map('intval',explode('-',$v));
    if($y<1970||$y>2100||!checkdate($m,$d,$y))throw new InvalidArgumentException('تاریخ نامعتبر');
    return $v;
}
function registry_reference_parse(string $kind,iterable $input):array {
    registry_reference_kind($kind);
    $aliases=[
        'national_code'=>['کد ملی','کدملی','national_code','national_id','owner_national_id','کد ملی مالک','کد ملی تاکسیران'],
        'vin'=>['VIN','vin','شماره VIN','شناسه خودرو'],
        'chassis'=>['chassis','شماره شاسی'],
        'plate'=>['plate','vehicle_plate','پلاک','پلاک خودرو','شماره پلاک'],
        'vehicle_model'=>['model_name','vehicle_model','مدل خودرو','نوع خودرو'],
        'document_number'=>['document_number','شماره مدرک','شماره پروانه','شماره بیمه نامه','شماره معاینه فنی','operating_code','شماره بهره برداری','smart_no','شماره شناسایی تاکسیران'],
        'issue_date'=>['issue_date','تاریخ صدور',$kind==='taxi_license'?'taxi_lic_issue':'op_lic_issue'],
        'expiry_date'=>['expiry_date','تاریخ انقضا','تاریخ اعتبار','تاریخ پایان اعتبار',match($kind){'taxi_license'=>'taxi_lic_expire','operation_license'=>'op_lic_expire','insurance'=>'insurance_expire','inspection'=>'tech_inspection_expire',default=>'expiry_date'}]
    ];
    $rows=[];$errors=[];$map=null;$line=0;$processed=0;$duplicates=0;
    foreach($input as $raw){
        if(++$line>registry_import_row_limit()+1||count($raw)>100)throw new RuntimeException('تعداد ردیف یا ستون بیش از حد مجاز است.');
        if(!array_filter($raw,fn($v)=>trim((string)$v)!==''))continue;
        if($map===null){
            $map=[];
            foreach($raw as $i=>$header){
                $h=registry_import_text(ltrim((string)$header,"\xEF\xBB\xBF"));
                foreach($aliases as $field=>$names)if(in_array($h,$names,true)){
                    if(isset($map[$field]))throw new RuntimeException('عنوان ستون تکراری: '.$field);
                    $map[$field]=$i;
                }
            }
            if(!isset($map['national_code'])||($kind!=='vehicles'&&!isset($map['expiry_date']))|| (in_array($kind,['vehicles','insurance','inspection','operation_license'],true)&&!isset($map['vin'])))throw new RuntimeException('ستون‌های کد ملی، VIN و تاریخ انقضا متناسب با نوع فایل الزامی هستند.');
            continue;
        }
        $processed++;
        try{
            $a=[];foreach($map as $field=>$i)$a[$field]=$raw[$i]??'';
            $code=$a['national_code']??'';if(is_int($code))$code=str_pad((string)$code,10,'0',STR_PAD_LEFT);
            $code=registry_import_digits(trim((string)$code));
            if(!registry_import_valid_code($code))throw new InvalidArgumentException('کد ملی نامعتبر');
            $vin=strtoupper(registry_import_text((string)($a['vin']??'')));
            if($kind!=='taxi_license'&&!preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D',$vin))throw new InvalidArgumentException('VIN معتبر ۱۷ نویسه‌ای الزامی است');
            if($kind==='taxi_license')$vin='';
            $chassis=$kind==='vehicles'?strtoupper(registry_import_text((string)($a['chassis']??''))):'';
            if($chassis!==''&&!preg_match('/^[A-Z0-9-]{3,60}$/D',$chassis))throw new InvalidArgumentException('شماره شاسی نامعتبر');
            $plate=registry_import_text((string)($a['plate']??''));
            $model=registry_import_text((string)($a['vehicle_model']??''));
            $number=registry_import_text((string)($a['document_number']??''));
            foreach([[$plate,80],[$model,120],[$number,100]] as [$value,$limit])if(mb_strlen($value)>$limit||preg_match('/[\x00-\x1f\x7f]/',$value))throw new InvalidArgumentException('طول یا نویسه نامعتبر');
            $issue=$kind==='vehicles'?null:registry_reference_date($a['issue_date']??'');
            $expiry=null;$quality='missing';$expiryRaw=null;
            if($kind!=='vehicles'&&trim((string)($a['expiry_date']??''))!==''){
                try{$expiry=registry_reference_date($a['expiry_date']);$quality='valid';}
                catch(InvalidArgumentException|RuntimeException $e){$quality='invalid';$expiryRaw=mb_substr(registry_import_text((string)$a['expiry_date']),0,80);}
            }
            if($issue&&$expiry&&$issue>$expiry)throw new InvalidArgumentException('تاریخ صدور پس از انقضا است');
            $identity=$kind==='taxi_license'?$code:$vin;
            $r=['national_code'=>$code,'vin'=>$vin?:null,'chassis'=>$chassis?:null,'plate'=>$plate?:null,'vehicle_model'=>$model?:null,'document_number'=>$number?:null,'issue_date'=>$issue,'expiry_date'=>$expiry,'expiry_quality'=>$quality,'expiry_raw'=>$expiryRaw];
            if(isset($rows[$identity])&&$rows[$identity]!==$r)throw new DomainException('هویت تکراری با اطلاعات متعارض؛ فایل را اصلاح کنید.');
            if(isset($rows[$identity])){$duplicates++;continue;}
            $rows[$identity]=$r;
        }catch(InvalidArgumentException $e){$errors[]=['row'=>$line,'reason'=>$e->getMessage()];}
    }
    if(!$rows)throw new RuntimeException('هیچ ردیف معتبر یافت نشد.');
    ksort($rows,SORT_STRING);
    return ['rows'=>$rows,'errors'=>$errors,'processed'=>$processed,'duplicate_count'=>$duplicates,'content_hash'=>registry_import_fingerprint($rows)];
}
function registry_reference_existing(string $kind,array $rows,bool $lock=false):array {
    $out=[];
    foreach(array_chunk(array_keys($rows),250) as $keys)foreach(query('SELECT identity_key,'.implode(',',REGISTRY_REFERENCE_FIELDS).',reference_date FROM registry_reference_records WHERE dataset=? AND identity_key IN ('.implode(',',array_fill(0,count($keys),'?')).') ORDER BY identity_key'.($lock?' FOR UPDATE':''),[$kind,...$keys])->fetchAll() as $r){$key=$r['identity_key'];unset($r['identity_key']);$out[$key]=$r;}
    ksort($out,SORT_STRING);return $out;
}
function registry_reference_plan(array $rows,array $old):array {
    $out=['changes'=>[],'new'=>0,'updated'=>0,'unchanged'=>0];
    foreach($rows as $key=>$r){
        $before=$old[$key]??null;
        if($before){
            foreach(['chassis','plate','vehicle_model','document_number','issue_date'] as $f)if($r[$f]===null)$r[$f]=$before[$f];
            // Missing or malformed dates cannot overwrite a previously verified expiration.
            if($before['expiry_quality']==='valid'&&$r['expiry_quality']!=='valid')foreach(['expiry_date','expiry_quality','expiry_raw'] as $f)$r[$f]=$before[$f];
            if($r===array_intersect_key($before,array_flip(REGISTRY_REFERENCE_FIELDS))){$out['unchanged']++;continue;}
            $out['updated']++;
        }else $out['new']++;
        $out['changes'][$key]=['before'=>$before,'after'=>$r];
    }
    return $out;
}
function registry_reference_version(string $kind,array $state,string $date,string $file,string $content):void {
    if(query('SELECT id FROM registry_import_jobs WHERE dataset=? AND (file_hash=? OR content_hash=?) LIMIT 1',[$kind,$file,$content])->fetchColumn())throw new RuntimeException('این فایل یا محتوای آن قبلاً ثبت شده است.');
    if($state['reference_date']!==null&&$date<=$state['reference_date'])throw new RuntimeException('تاریخ مرجع باید جدیدتر از آخرین ایمپورت باشد.');
}
function registry_reference_preview(string $kind,array $upload,string $date):array {
    registry_reference_kind($kind);$ctx=registry_import_context();
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('بارگذاری ناموفق است.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size||$size>REGISTRY_IMPORT_MAX_BYTES)throw new RuntimeException('حداکثر حجم ۵ مگابایت است.');
    $ext=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
    if(!in_array($ext,['csv','xlsx'],true))throw new RuntimeException('فقط XLSX یا CSV مجاز است.');
    $date=registry_import_reference($date);$file=hash_file('sha256',$path);
    return registry_reference_preview_rows($kind,$ext==='csv'?registry_import_csv($path):registry_import_xlsx($path),$date,$file);
}
function registry_reference_preview_rows(string $kind,iterable $input,string $date,string $file):array {
    $ctx=registry_import_context();$p=registry_reference_parse($kind,$input);
    $state=query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=?',[$kind])->fetch();
    if(!$state)throw new RuntimeException('مهاجرت مرجع کامل نشده است.');
    registry_reference_version($kind,$state,$date,$file,$p['content_hash']);
    $old=registry_reference_existing($kind,$p['rows']);$plan=registry_reference_plan($p['rows'],$old);
    if(!$plan['changes'])throw new RuntimeException('فایل تغییر معتبری ایجاد نمی‌کند.');
    return $p+['kind'=>$kind,'context'=>$ctx,'file_hash'=>$file,'reference'=>$date,'state'=>$state,'snapshot'=>hash('sha256',json_encode($old,JSON_THROW_ON_ERROR)),'counts'=>array_intersect_key($plan,array_flip(['new','updated','unchanged'])),'token'=>bin2hex(random_bytes(24)),'expires'=>time()+900];
}
function registry_reference_apply(array $p):int {
    require_permission('imports.execute');return registry_reference_apply_context($p,registry_import_context());
}
function registry_reference_apply_context(array $p,array $ctx,?callable $finish=null,?callable $progress=null):int {
    $kind=registry_reference_kind($p['kind']);
    if($p['context']!==$ctx||$p['expires']<time())throw new RuntimeException('پیش‌نمایش منقضی یا نامعتبر است.');
    $db=db();$db->beginTransaction();
    try{
        $state=query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=? FOR UPDATE',[$kind])->fetch();
        if(!$state||$state!==$p['state'])throw new RuntimeException('نسخه مرجع تغییر کرده؛ دوباره پیش‌نمایش بگیرید.');
        registry_reference_version($kind,$state,$p['reference'],$p['file_hash'],$p['content_hash']);
        $old=registry_reference_existing($kind,$p['rows'],true);
        if(!hash_equals($p['snapshot'],hash('sha256',json_encode($old,JSON_THROW_ON_ERROR))))throw new RuntimeException('اطلاعات از زمان پیش‌نمایش تغییر کرده است.');
        $plan=registry_reference_plan($p['rows'],$old);
        query('INSERT INTO registry_import_jobs(dataset,company_id,actor_id,reference_date,file_hash,content_hash,processed,inserted_count,updated_count,unchanged_count,invalid_count,duplicate_count) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$kind,$ctx['company'],$ctx['actor'],$p['reference'],$p['file_hash'],$p['content_hash'],$p['processed'],$plan['new'],$plan['updated'],$plan['unchanged'],count($p['errors']),(int)($p['duplicate_count']??0)]);
        $id=(int)$db->lastInsertId();
        $inserts=[];$updates=[];$logs=[];
        foreach($plan['changes'] as $key=>$change){
            $after=$change['after'];$write=$after+['reference_date'=>$p['reference']];
            if($change['before']===null)$inserts[]=[$kind,(string)$key,...array_values($write)];
            else $updates[$key]=$write;
            $logs[]=[$id,(string)$key,$change['before']===null?null:json_encode($change['before'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
        }
        $done=0;$advance=static function(int $count)use(&$done,$progress,$plan):void{$done+=$count;if($progress)$progress($done,count($plan['changes']));};
        if($progress)$progress(0,count($plan['changes']));
        registry_batch_insert('registry_reference_records',['dataset','identity_key',...REGISTRY_REFERENCE_FIELDS,'reference_date'],$inserts,$advance);
        registry_batch_update('registry_reference_records','identity_key',[...REGISTRY_REFERENCE_FIELDS,'reference_date'],$updates,$kind,$advance);
        registry_batch_insert('registry_reference_changes',['job_id','identity_key','before_data','after_data'],$logs);
        query('UPDATE registry_import_jobs SET created_at=NOW() WHERE id=?',[$id]);
        query('UPDATE registry_import_state SET reference_date=?,last_job_id=? WHERE dataset=?',[$p['reference'],$id,$kind]);
        query('INSERT INTO activity_logs(company_id,user_id,action,details) VALUES(?,?,?,?)',[$ctx['company'],$ctx['actor'],'registry.reference.import','job_id='.$id]);
        if($finish)$finish($id);
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function registry_reference_post(string $action):never {
    require_permission('imports.execute');if(!registry_reference_ready())throw new RuntimeException('مهاجرت ۰۴۲ لازم است.');
    $kind=registry_reference_kind((string)($_POST['kind']??''));
    if($action==='cancel_queue'){registry_queue_cancel((int)($_POST['queue_id']??0));}
    elseif($action==='reverse_import'){
        if(($_POST['confirm_reversal']??'')!=='1')throw new RuntimeException('تأیید بازیابی الزامی است.');
        registry_reverse_latest($kind,(int)($_POST['job_id']??0),(string)($_POST['reason']??''));$_SESSION['flash']='بازیابی ثبت شد.';
    }elseif($action==='preview'){unset($_SESSION['registry_reference_preview']);registry_mapping_stage($kind,$_FILES['registry_file']??[],(string)($_POST['reference_date']??''));}
    elseif($action==='map_columns')$_SESSION['registry_reference_preview']=registry_mapping_confirm($kind,$_POST);
    elseif($action==='cancel')registry_mapping_cancel_current();
    elseif($action==='apply'){
        $p=registry_mapping_preview_current($_SESSION['registry_reference_preview']??null,$kind);
        if(!$p||$p['kind']!==$kind||!hash_equals($p['token'],(string)($_POST['preview_token']??'')))throw new RuntimeException('پیش‌نمایش نامعتبر است.');
        if($p['errors']&&($_POST['accept_invalid']??'')!=='1')throw new RuntimeException('رد شدن ردیف‌های نامعتبر باید تأیید شود.');
        if(config('REGISTRY_IMPORT_WORKER_ENABLED','0')==='1'){$id=registry_queue_submit($kind,$p);registry_mapping_preview_delete($p);$queued=true;}
        else{$id=registry_reference_apply($p);registry_mapping_preview_delete($p);$queued=false;}
        unset($_SESSION['registry_reference_preview']);
        registry_import_result_redirect($kind,$id,$queued);
    }else throw new RuntimeException('عملیات نامعتبر است.');
    header('Location: ?page=registry_reference&kind='.rawurlencode($kind));exit;
}
function registry_reference_export():void {
    require_permission('imports.execute');$kind=registry_reference_kind((string)($_GET['kind']??''));
    if(($_GET['export']??'')==='template'){
        $fields=$kind==='vehicles'?['کد ملی','VIN','شماره شاسی','پلاک خودرو','مدل خودرو']:($kind==='taxi_license'?['کد ملی','شماره مدرک','تاریخ صدور','تاریخ انقضا']:['کد ملی','VIN','پلاک خودرو','شماره مدرک','تاریخ صدور','تاریخ انقضا']);
        export_excel_xlsx($kind.'-template',$fields,[]);exit;
    }
    $p=registry_mapping_preview_current($_SESSION['registry_reference_preview']??null,$kind);
    if(!$p)throw new RuntimeException('پیش‌نمایش نامعتبر است.');
    export_excel_xlsx($kind.'-errors',['ردیف','علت'],array_map(fn($r)=>[fa_digits($r['row']),$r['reason']],$p['errors']));exit;
}
function render_registry_reference():void {
    require_permission('imports.view');$kind=registry_reference_kind((string)($_GET['kind']??'vehicles'));
    echo '<section class="card sy-module-heading"><div><h1>ورود و به‌روزرسانی اطلاعات</h1><p class="muted">'.e(REGISTRY_REFERENCE_LABELS[$kind]).' — بانک اطلاعات مرجع</p></div><a class="button-link secondary" href="?page=registry_import">انتخاب بانک دیگر</a></section>';
    if(!registry_reference_ready()){echo '<p class="notice" role="alert">مهاجرت ۰۴۲ لازم است.</p>';return;}
    registry_mapping_cleanup_expired();
    $mapping=registry_mapping_current($kind);
    $p=registry_mapping_preview_current($_SESSION['registry_reference_preview']??null,$kind);
    if(!$p)unset($_SESSION['registry_reference_preview']);
    $result=registry_import_take_result($kind);
    if(can('imports.execute')||$result)registry_import_stepper($result?6:($mapping?2:($p?4:1)));
    registry_import_completion_notice($result);
    $last=query('SELECT j.*,c.name company_name,u.full_name actor_name FROM registry_import_state s JOIN registry_import_jobs j ON j.id=s.last_job_id LEFT JOIN companies c ON c.id=j.company_id LEFT JOIN users u ON u.id=j.actor_id WHERE s.dataset=?',[$kind])->fetch();
    echo '<section class="card sy-import-latest"><h2>'.e(REGISTRY_REFERENCE_LABELS[$kind]).'</h2><p class="sy-import-latest__meta"><strong>آخرین ایمپورت موفق:</strong> '.($last?e(jalali_datetime($last['created_at'])):'ثبت نشده').($last?' <span>شرکت: '.e($last['company_name']??'مدیریت کل').'</span><span>کاربر: '.e($last['actor_name']??'—').'</span><span>تاریخ مرجع: '.e(jalali_datetime($last['reference_date'],true)).'</span>':'').'</p>';
    if($last){echo '<div class="stats">';foreach(['processed'=>'پردازش‌شده','inserted_count'=>'جدید','updated_count'=>'به‌روزرسانی','unchanged_count'=>'بدون تغییر','invalid_count'=>'نامعتبر','duplicate_count'=>'تکراری'] as $f=>$label)echo '<article class="stat"><span>'.e($label).'</span><b>'.e(fa_digits($last[$f])).'</b></article>';echo '</div>';}
    echo '</section>';
    registry_reversal_panel($kind,$last?:null);
    registry_queue_panel($kind);
    if(can('imports.execute')){
        if($mapping){echo '<section class="card sy-import-selected"><h2>بانک انتخاب‌شده: '.e(REGISTRY_REFERENCE_LABELS[$kind]).'</h2><p>برای تغییر بانک، این مرحله را لغو کنید و از فهرست بانک‌ها انتخاب تازه‌ای انجام دهید.</p></section>';registry_mapping_panel($kind);}
        elseif(!$p||$p['kind']!==$kind||$p['context']!==registry_import_context()||$p['expires']<time()){
            if($kind==='vehicles'||in_array($kind,['taxi_license','operation_license','insurance','inspection'],true))echo '<p class="sy-import-security-note">برای خودرو و مدارک وابسته به خودرو، VIN معتبر الزامی است؛ شماره پلاک به‌تنهایی شناسه یکتا نیست.</p>';
            registry_import_upload_form($kind,false);
        }else{
            echo '<section class="card sy-import-preview"><h2>۴. پیش‌نمایش تغییرات — '.e(REGISTRY_REFERENCE_LABELS[$kind]).'</h2>';
            foreach(['new'=>'جدید','updated'=>'به‌روزرسانی','unchanged'=>'بدون تغییر'] as $f=>$label)echo '<p>'.e($label).' : '.e(fa_digits($p['counts'][$f])).'</p>';
            echo '<p>نامعتبر: '.e(fa_digits(count($p['errors']))).' — تکراری: '.e(fa_digits($p['duplicate_count']??0)).'</p><div class="table-wrap"><table><thead><tr><th>شناسه</th><th>کد ملی</th><th>انقضا</th><th>وضعیت تاریخ</th></tr></thead><tbody>';
            foreach(array_slice($p['rows'],0,20,true) as $key=>$r)echo '<tr><td>'.e($key).'</td><td>'.e(fa_digits($r['national_code'])).'</td><td>'.e(jalali_datetime($r['expiry_date'],true)).'</td><td>'.e(['valid'=>'معتبر','missing'=>'فاقد تاریخ','invalid'=>'نامعتبر'][$r['expiry_quality']]).'</td></tr>';
            $writeCount=(int)($p['counts']['new']??0)+(int)($p['counts']['updated']??0);
            echo '</tbody></table></div><form method="post" class="sy-import-apply-form" data-import-count="'.$writeCount.'" data-import-action="apply">'.csrf_field().'<input type="hidden" name="action" value="apply"><input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="preview_token" value="'.e($p['token']).'">';
            if($p['errors'])echo '<a href="?page=registry_reference&kind='.e($kind).'&export=errors">گزارش خطا</a><label><input type="checkbox" name="accept_invalid" value="1" required> فقط ردیف‌های قابل ثبت اعمال شوند</label>';
            echo '<button class="sy-import-action-submit" name="action" value="apply">۵. تأیید و ثبت '.e(fa_digits($writeCount)).' تغییر</button> <button name="action" value="cancel" formnovalidate>انصراف</button><div class="sy-import-loader" data-import-loader hidden role="status" aria-live="polite"><span class="sy-import-loader__spinner" aria-hidden="true"></span><div><strong data-import-loader-title>در حال ثبت اطلاعات</strong><small data-import-loader-detail></small><progress aria-label="در حال ثبت ردیف‌ها"></progress></div></div></form></section>';
        }
    }
    if(can('imports.history.view')){
        echo '<section class="card"><h2>سوابق ایمپورت</h2><div class="table-wrap"><table><thead><tr><th>زمان</th><th>شرکت</th><th>کاربر</th><th>تعداد پردازش</th><th>تکراری</th><th>تاریخ مرجع</th></tr></thead><tbody>';
        foreach(query('SELECT j.*,c.name company_name,u.full_name actor_name FROM registry_import_jobs j LEFT JOIN companies c ON c.id=j.company_id LEFT JOIN users u ON u.id=j.actor_id WHERE j.dataset=? ORDER BY j.id DESC LIMIT 50',[$kind])->fetchAll() as $r)echo '<tr><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.e($r['company_name']??'مدیریت کل').'</td><td>'.e($r['actor_name']??'—').'</td><td>'.e(fa_digits($r['processed'])).'</td><td>'.e(fa_digits($r['duplicate_count'])).'</td><td>'.e(jalali_datetime($r['reference_date'],true)).'</td></tr>';
        echo '</tbody></table></div></section>';
    }
}

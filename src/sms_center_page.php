<?php
declare(strict_types=1);
require_once __DIR__.'/sms_inbox_page.php';
function sms_center_post(string $action):never {
    $company=tenant_id();$actor=(int)user()['id'];
    if(!sms_queue_ready())throw new RuntimeException('ابتدا مهاجرت ۰۴۰ را اجرا کنید.');
    if(str_starts_with($action,'inbox_')&&sms_inbox_post($company,$action)){header('Location: ?page=sms_center&tab=inbox');exit;}
    if($action==='save_reminder'){sms_reminder_save($company,$actor,$_POST);header('Location: ?page=sms_center&tab=reminders');exit;}
    if($action==='disable_reminder'){sms_reminder_disable($company,(int)($_POST['rule_id']??0));header('Location: ?page=sms_center&tab=reminders');exit;}
    if($action==='preview'){
        unset($_SESSION['sms_preview'],$_SESSION['sms_document_selection']);
        $kind=(string)($_POST['kind']??'');
        if(in_array($kind,['taxi_license','operation_license','insurance','inspection'],true)){
            $source=sms_audience_documents($company,$kind,$_POST);
            if(!empty($source['selection_required'])){
                $_SESSION['sms_document_selection']=['company'=>$company,'actor'=>$actor,'kind'=>$kind,'input'=>sms_document_selection_input($_POST),'token'=>bin2hex(random_bytes(24)),'expires'=>time()+900];
                redirect('sms_center','برای شماره‌های دارای چند مدرک، مدرک دقیق را انتخاب کنید.');
            }
        }
        $_SESSION['sms_preview']=sms_build_preview($company,$actor,$_POST,$_FILES['sms_file']??[]);
        redirect('sms_center');
    }
    if($action==='select_documents'){
        $s=$_SESSION['sms_document_selection']??null;
        if(!$s||$s['company']!==$company||$s['actor']!==$actor||$s['expires']<time()||!hash_equals($s['token'],(string)($_POST['selection_token']??'')))throw new RuntimeException('فهرست انتخاب مدرک منقضی یا نامعتبر است؛ جستجو را دوباره اجرا کنید.');
        $input=$s['input'];$input['document_choice']=$_POST['document_choice']??[];
        $source=sms_audience_documents($company,$s['kind'],$input);
        if(!empty($source['selection_required']))throw new RuntimeException('برای هر شماره، یک مدرک یا خودرو انتخاب کنید.');
        $_SESSION['sms_preview']=sms_build_preview($company,$actor,$input);
        unset($_SESSION['sms_document_selection']);redirect('sms_center');
    }
    if($action==='cancel_document_selection'){unset($_SESSION['sms_document_selection']);redirect('sms_center');}
    if($action==='discard'){unset($_SESSION['sms_preview'],$_SESSION['sms_document_selection']);redirect('sms_center');}
    if($action==='confirm'){
        $p=$_SESSION['sms_preview']??null;
        if(!$p||!hash_equals($p['request_key'],(string)($_POST['request_key']??'')))throw new RuntimeException('پیش‌نمایش معتبر نیست.');
        if($p['errors']&&($_POST['accept_invalid']??'')!=='1')throw new RuntimeException('حذف شماره‌های نامعتبر باید تأیید شود.');
        $id=sms_enqueue_preview($p,$company,$actor);unset($_SESSION['sms_preview']);
        redirect('sms_center','ارسال در صف پایدار ثبت شد؛ شماره عملیات: '.fa_digits((string)$id));
    }
    if($action==='cancel'){sms_cancel_campaign($company,$actor,(int)($_POST['campaign_id']??0));redirect('sms_center','پیامک‌های ارسال‌نشده لغو شدند.');}
    if($action==='retry_preflight'){if(($_POST['confirm_retry']??'')!=='1')throw new RuntimeException('تأیید تلاش مجدد لازم است.');$n=sms_retry_preflight_campaign($company,$actor,(int)($_POST['campaign_id']??0));redirect('sms_center',$n?'ارسال‌های قطع‌شده پیش از ارتباط با ارائه‌دهنده دوباره در صف قرار گرفتند.':'مورد قابل تلاش مجدد پیدا نشد.');}
    if($action==='save_template'){sms_template_save($company,$actor,$_POST);redirect('sms_center','قالب ذخیره شد.');}
    if($action==='archive_template'){sms_template_archive($company,(int)($_POST['template_id']??0));redirect('sms_center','قالب بایگانی شد.');}
    throw new RuntimeException('عملیات مرکز پیامک نامعتبر است.');
}
function sms_document_selection_input(array $post):array {
    $out=[];$fields=['kind'=>16,'document_status'=>32,'date_from'=>20,'date_to'=>20,'search'=>160,'sms_history'=>16,'title'=>160,'body'=>3000,'template_id'=>20,'schedule_date'=>20,'schedule_time'=>12,'excluded'=>50000];
    foreach($fields as $key=>$max){$v=$post[$key]??'';if(is_string($v)&&strlen($v)<=$max*4&&mb_strlen($v)<=$max)$out[$key]=$v;}
    $lines=$post['lines']??[];$out['lines']=is_array($lines)?array_values(array_filter($lines,static fn($v)=>is_string($v)&&strlen($v)<=720)):[];
    if(count($out['lines'])>100)throw new RuntimeException('تعداد خطوط انتخابی بیش از حد مجاز است.');
    return $out;
}
function sms_center_allowed():void {
    if(!can('sms.send')&&!can('sms.reports.view')&&!can('sms.settings.manage')&&!can('sms.templates.manage')){http_response_code(403);exit('دسترسی مجاز نیست');}
}
function sms_center_export():void {
    $company=tenant_id();$actor=(int)user()['id'];
    $type=(string)($_GET['export']??'');
    if($type==='template'){require_permission('sms.send');export_excel_xlsx('sms-recipients',['شماره همراه','نام','نام خانوادگی','کد ملی','پلاک خودرو','خط'],[]);exit;}
    if($type==='preview_errors'){
        $p=$_SESSION['sms_preview']??null;
        if(!$p||$p['company']!==$company||$p['actor']!==$actor||$p['expires']<time())throw new RuntimeException('پیش‌نمایش معتبر نیست.');
        export_excel_xlsx('sms-preview-errors',['ردیف','علت'],array_map(static fn($r)=>[fa_digits($r['row']),$r['reason']],$p['errors']));exit;
    }
    if($type==='report'){
        require_permission('sms.reports.view');
        $id=filter_var($_GET['campaign_id']??null,FILTER_VALIDATE_INT);
        if(!$id||!query('SELECT id FROM sms_campaigns WHERE id=? AND company_id=?',[$id,$company])->fetchColumn())throw new RuntimeException('گزارش متعلق به شرکت نیست.');
        $rows=query('SELECT mobile,message,segments,status,provider_id,failure_stage,send_attempted_at,started_at,finished_at FROM sms_queue WHERE company_id=? AND campaign_id=? ORDER BY id LIMIT 1001',[$company,$id])->fetchAll();
        if(count($rows)>1000)throw new RuntimeException('تعداد رکوردهای گزارش بیش از محدوده مجاز است.');
        $labels=sms_status_labels();
        export_excel_xlsx('sms-campaign-'.$id,['شماره همراه','متن','بخش','وضعیت','مرحله خطا','تلاش ارسال','شناسه ارائه‌دهنده','شروع ارسال','نتیجه'],array_map(static fn($r)=>[fa_digits($r['mobile']),$r['message'],fa_digits($r['segments']),$labels[$r['status']]??$r['status'],match($r['failure_stage']){'preflight'=>'پیش‌بررسی؛ ارسال نشده','provider_rejected'=>'پس از شروع ارسال؛ پاسخ ناموفق',default=>'—'},jalali_datetime($r['send_attempted_at']),fa_digits((string)$r['provider_id']),jalali_datetime($r['started_at']),jalali_datetime($r['finished_at'])],$rows));exit;
    }
}
function sms_status_labels():array{return ['queued'=>'در انتظار','processing'=>'در حال پردازش','accepted'=>'پذیرفته‌شده','delivered'=>'تحویل‌شده','delivery_failed'=>'تحویل‌ناموفق','failed'=>'خطای ارسال','unknown'=>'نامشخص','cancelled'=>'لغوشده'];}
/** Render explicit source groups so a central line does not silently change a saved local selection. */
function sms_render_line_options(array $catalog,array $chosen=[]):void {
    $rendered=[];
    foreach(['shared'=>'بانک مرکزی رانندگان','local'=>'خطوط اختصاصی شرکت'] as $group=>$label){
        if(empty($catalog[$group]))continue;
        echo '<optgroup label="'.e($label).'">';
        foreach($catalog[$group] as $key=>$name){
            $value=$group==='shared'?(string)$key:(string)$name;
            $rendered[]=$value;
            echo '<option value="'.e($value).'"'.(in_array($value,$chosen,true)?' selected':'').'>'.e($name).'</option>';
        }
        echo '</optgroup>';
    }
    foreach($chosen as $value)if(is_string($value)&&!in_array($value,$rendered,true))echo '<option value="'.e($value).'" selected>خط ذخیره‌شده (دیگر در فهرست موجود نیست)</option>';
}
function sms_campaign_progress_response(int $company,int $actor,int $id):never {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0');
    if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
    if(!can('sms.send')&&!can('sms.reports.view')){http_response_code(403);echo '{"error":"دسترسی مجاز نیست."}';exit;}
    $scope=can('sms.reports.view')?'':' AND actor_id=?';
    $args=can('sms.reports.view')?[$id,$company]:[$id,$company,$actor];
    $campaign=query('SELECT id,title,recipient_count FROM sms_campaigns WHERE id=? AND company_id=?'.$scope,$args)->fetch();
    if(!$campaign){http_response_code(404);echo '{"error":"عملیات در دسترس نیست."}';exit;}
    $counts=['queued'=>0,'processing'=>0,'accepted'=>0,'delivered'=>0,'delivery_failed'=>0,'failed'=>0,'unknown'=>0,'cancelled'=>0];
    foreach(query('SELECT status,COUNT(*) n FROM sms_queue WHERE campaign_id=? AND company_id=? GROUP BY status',[$id,$company])->fetchAll() as $row){
        if(array_key_exists($row['status'],$counts))$counts[$row['status']]=(int)$row['n'];
    }
    $total=array_sum($counts);$sent=$counts['accepted']+$counts['delivered']+$counts['delivery_failed'];
    $remaining=$counts['queued']+$counts['processing'];$retryable=0;
    if(sms_recovery_ready())$retryable=(int)query("SELECT COUNT(*) FROM sms_queue WHERE company_id=? AND campaign_id=? AND status='failed' AND ((failure_stage='preflight' AND send_attempted_at IS NULL) OR (failure_stage='provider_rejected' AND send_attempted_at IS NOT NULL AND provider_code>0))",[$company,$id])->fetchColumn();
    $oldest=(string)(query("SELECT MIN(scheduled_at) FROM sms_queue WHERE company_id=? AND campaign_id=? AND status='queued' AND scheduled_at<=NOW()",[$company,$id])->fetchColumn()?:'');
    $age=$oldest!==''?max(0,time()-strtotime($oldest)):0;$workerEnabled=config('SMS_WORKER_ENABLED','0')==='1';
    $workerState=$remaining===0?'idle':(!$workerEnabled?'disabled':($age>=300?'stalled':'active'));
    echo json_encode(['id'=>(int)$id,'title'=>(string)$campaign['title'],'total'=>$total,'sent'=>$sent,'remaining'=>$remaining,'failed'=>$counts['failed']+$counts['delivery_failed'],'retryable'=>$retryable,'progress'=>$total?min(100,(int)floor($sent*100/$total)):0,'counts'=>$counts,'worker_state'=>$workerState,'worker_enabled'=>$workerEnabled],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
}
function render_sms_center(int $company):void {
    sms_center_allowed();$actor=(int)user()['id'];
    if(!sms_queue_ready()){if(isset($_GET['progress'])){http_response_code(503);exit;}echo '<div class="alert error">مهاجرت ۰۴۰ هنوز اجرا نشده است.</div>';return;}
    if(isset($_GET['progress'])){ $id=filter_var($_GET['progress'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]); if(!$id){http_response_code(400);exit;} sms_campaign_progress_response($company,$actor,(int)$id); }
    echo '<link rel="stylesheet" href="assets/sms-center.css?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/sms-center.css')).'">';
    $draft=$_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='preview'?$_POST:[];
    $draftValue=static function(string $key,string $default='')use($draft):string{$value=$draft[$key]??$default;return is_scalar($value)?(string)$value:$default;};
    $draftLines=is_array($draft['lines']??null)?array_values(array_filter($draft['lines'],static fn($value)=>is_string($value)&&strlen($value)<=720)):[];
    echo '<section class="card sy-module-heading"><div><h1>مرکز ارسال پیامک</h1><p class="muted">پیش‌نمایش و تأیید مستقل، ارسال با حساب همین شرکت و پیگیری صف.</p></div></section>';
    $s=sms_settings_public($company);$registryGlobal=sms_registry_global(sms_registry_policy($company));
    $scopeLabel=$registryGlobal?'کل بانک مرکزی رانندگان و مشتریان شرکت':'فقط مشتریان ثبت‌شده شرکت';
    $accountReady=$s&&(int)$s['enabled']===1&&$s['connection_status']==='verified';
    $senderLine=trim((string)($s['provider_line']??''));$senderLine=$senderLine!==''?fa_digits($senderLine):'پس از تأیید حساب نمایش داده می‌شود';
    echo '<section class="card sy-sms-status"><div class="sy-sms-status__summary"><div><span class="sy-sms-status__eyebrow">فرستنده و وضعیت سرویس</span><strong class="sy-sms-status__badge '.($accountReady?'is-ready':'is-warning').'">'.($accountReady?'فعال و تأییدشده':'آماده نیست').'</strong></div><p>'.($accountReady?'پس از پیش‌نمایش و تأیید، پیامک در صف همین شرکت ثبت می‌شود.':'برای فعال‌سازی ارسال، حساب همین شرکت را در تنظیمات تکمیل و تأیید کنید.').'</p></div><div class="sy-sms-status__meta"><span>خط فرستنده: '.e($senderLine).'</span><span>خط تاکسیرانی فقط برای انتخاب گیرندگان است.</span><span>مخاطبان مجاز: '.e($scopeLabel).'</span><span>ارسال از صف سرور انجام می‌شود.</span></div>';
    if(can('sms.settings.view'))echo '<a class="button-link secondary" href="?page=sms_settings">تنظیمات حساب پیامک</a>';
    echo '</section>';
    $p=$_SESSION['sms_preview']??null;
    if($p&&($p['company']!==$company||$p['actor']!==$actor||$p['expires']<time())){unset($_SESSION['sms_preview']);$p=null;}
    if($p&&in_array($p['audience_mode'],['lines','search','all','documents'],true)&&(!can('customers.view')||!hash_equals(sms_registry_policy($company),(string)($p['registry_policy']??'company:default')))){unset($_SESSION['sms_preview']);$p=null;echo '<p class="notice">محدوده دسترسی مخاطبان تغییر کرده است. پیش‌نمایش جدید بسازید.</p>';}
    $selection=$_SESSION['sms_document_selection']??null;
    if($selection){
        if($selection['company']!==$company||$selection['actor']!==$actor||$selection['expires']<time()){unset($_SESSION['sms_document_selection']);}
        else{
            $current=sms_audience_documents($company,$selection['kind'],$selection['input']);
            if(empty($current['selection_required']))unset($_SESSION['sms_document_selection']);
            else{
                echo '<section class="card"><h2>انتخاب مدرک یا خودرو برای شماره‌های مشترک</h2><p>برای هر شماره یک ردیف انتخاب می‌شود تا متن پیامک فقط از همان راننده و مدرک ساخته شود.</p><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="select_documents"><input type="hidden" name="selection_token" value="'.e($selection['token']).'">';
                foreach($current['groups'] as $phone=>$options){
                    echo '<label class="wide">شماره '.e(fa_digits($phone)).'<select name="document_choice['.e($phone).']" required><option value="">یک مورد را انتخاب کنید</option>';
                    foreach($options as $key=>$row){$parts=array_filter([$row['driver_name'],fa_digits($row['national_code']),$row['line_name'],isset($row['vehicle_plate'])?fa_digits((string)$row['vehicle_plate']):'', $row['document_number']?'مدرک '.(string)$row['document_number']:'', $row['expiry_date']?'انقضا '.$row['expiry_date']:'']);echo '<option value="'.e($key).'">'.e(implode(' | ',$parts)).'</option>';}
                    echo '</select></label>';
                }
                echo '<div class="wide sy-sms-form-actions"><button>ادامه و ساخت پیش‌نمایش پیامک</button></div></form><form method="post" class="sy-sms-form-actions">'.csrf_field().'<input type="hidden" name="action" value="cancel_document_selection"><button class="secondary">انصراف</button></form></section>';
                return;
            }
        }
    }
    if($p){
        echo '<section class="card sy-sms-panel"><h2>تأیید نهایی ارسال</h2><div class="stats"><article class="stat"><span>گیرندگان</span><b>'.e(fa_digits(count($p['recipients']))).'</b></article><article class="stat"><span>کل بخش‌ها</span><b>'.e(fa_digits($p['segments'])).'</b></article><article class="stat"><span>نامعتبر</span><b>'.e(fa_digits(count($p['errors']))).'</b></article></div><p>زمان ثبت برای ارسال: '.e(jalali_datetime($p['scheduled_at'])).' | حساب: شرکت جاری (شناسه '.e(fa_digits($company)).')</p><div class="table-wrap sy-sms-preview-table" tabindex="0" role="region" aria-label="پیش‌نمایش پیامک‌ها"><table><thead><tr><th>شماره همراه</th><th>مخاطب و مدرک</th><th>متن نهایی</th><th>کدگذاری</th><th>بخش</th></tr></thead><tbody>';
        foreach($p['recipients'] as $r){$v=$r['display']??[];$meta=array_filter([$v['driver_name']??'',isset($v['national_code'])?fa_digits($v['national_code']):'',isset($v['vehicle_plate'])?fa_digits($v['vehicle_plate']):'',$v['line_name']??'',$v['document_type']??'',$v['document_number']??'',$v['expiry_date']??'',isset($v['last_sms'])?'آخرین ارسال: '.jalali_datetime($v['last_sms']):'']);echo '<tr><td>'.e(fa_digits($r['mobile'])).'</td><td>'.e(implode(' | ',$meta)).'</td><td>'.e($r['message']).'</td><td>'.e($r['encoding']).'</td><td>' .e(fa_digits($r['segments'])).'</td></tr>';}
        echo '</tbody></table></div><form method="post">'.csrf_field().'<input type="hidden" name="action" value="confirm"><input type="hidden" name="request_key" value="'.e($p['request_key']).'">';
        $sampleRecipients=array_values($p['recipients']);$sampleMessage=(string)($sampleRecipients[0]['message']??'');
        if($sampleMessage!=='')echo '<details class="sy-sms-phone-preview"><summary>پیش‌نمایش پیامک در تلفن</summary><div><span>پیامک سامانه</span><p>'.e($sampleMessage).'</p></div></details>';
        $estimate=sms_budget_estimate($company,(int)$p['segments']);
        echo '<p>سقف برآورد هزینه: '.($estimate===null?'تعرفه حداکثری تنظیم نشده است':e(fa_digits(number_format($estimate))).' ریال').'</p>';
        if($p['errors'])echo '<p><a href="?page=sms_center&amp;export=preview_errors">خروجی شماره‌های نامعتبر</a></p><label><input type="checkbox" name="accept_invalid" value="1" required> فقط گیرندگان معتبر ارسال شوند.</label>';
        echo '<button>تأیید و ثبت در صف ارسال</button></form><form method="post" class="sy-sms-form-actions">'.csrf_field().'<input type="hidden" name="action" value="discard"><button class="secondary">انصراف</button></form></section>';
    }else{
        $tab=(string)($_GET['tab']??'normal');
        $smsTabLink=static function(string $label,string $key)use($tab):string{return '<a class="sy-sms-nav__link'.($tab===$key?' is-active':'').'" href="?page=sms_center&amp;tab='.e($key).'"'.($tab===$key?' aria-current="page"':'').'>'.e($label).'</a>';};
        echo '<nav class="card sy-sms-nav" aria-label="بخش‌های مرکز پیامک"><div class="sy-sms-nav__primary"><span class="sy-sms-nav__group-title">روش ارسال</span><div class="sy-sms-nav__links">'.$smsTabLink('به رانندگان','normal').$smsTabLink('لیست دلخواه (اکسل)','excel');
        if(can('sms.send')&&can('customers.view'))foreach(REGISTRY_REFERENCE_LABELS as $key=>$label)if($key!=='vehicles')echo $smsTabLink($label,$key);
        echo $smsTabLink('صف ارسال','history').'</div></div><div class="sy-sms-nav__secondary"><span class="sy-sms-nav__group-title">مدیریت</span><div class="sy-sms-nav__links">';
        if(can('sms.templates.manage'))echo $smsTabLink('قالب‌ها','templates');
        if(can('sms.reports.view')||can('sms.send'))echo '<a class="sy-sms-nav__link" href="?page=sms_reports">گزارش‌ها</a>';
        if(can('sms.reminders.manage')&&can('customers.view'))echo $smsTabLink('یادآوری خودکار','reminders');
        if(can('sms.settings.view'))echo '<a class="sy-sms-nav__link" href="?page=sms_settings">تنظیمات حساب</a>';
        if(can('sms.settings.manage'))echo $smsTabLink('صندوق ورودی','inbox').$smsTabLink('ارسال آزمایشی','test');
        echo '</div></div></nav>';
        if($tab==='inbox'){render_sms_inbox($company);}
        elseif($tab==='reminders'){render_sms_reminders($company);}
        elseif(can('sms.settings.manage')&&$tab==='test'){
            echo '<section class="card"><h2>ارسال پیامک آزمایشی</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="preview"><input type="hidden" name="kind" value="test"><label>شماره همراه آزمایشی<input name="numbers" required inputmode="tel" autocomplete="off" dir="ltr" value="'.e($draftValue('numbers')).'"></label><div class="wide"><button>پیش‌نمایش پیامک آزمایشی</button></div></form></section>';
        }elseif(can('sms.send')&&(in_array($tab,['normal','excel'],true)||(can('customers.view')&&in_array($tab,['taxi_license','operation_license','insurance','inspection'],true)))){
            $templates=query('SELECT id,title FROM sms_templates WHERE company_id=? AND archived_at IS NULL ORDER BY title LIMIT 100',[$company])->fetchAll();
            echo '<section class="card sy-sms-panel"><h2>'.($tab==='normal'?'ارسال پیامک عادی':($tab==='excel'?'ارسال با فایل اکسل یا CSV':e(REGISTRY_REFERENCE_LABELS[$tab]))).'</h2><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="preview"><input type="hidden" name="kind" value="'.e($tab).'"><label class="wide">عنوان عملیات<input name="title" maxlength="160" required value="'.e($draftValue('title')).'"></label>';
            if($tab==='excel')echo '<label class="wide">فایل گیرندگان<input type="file" name="sms_file" accept=".xlsx,.csv" required><a href="?page=sms_center&amp;export=template">قالب نمونه</a></label>';
            elseif(isset(REGISTRY_REFERENCE_LABELS[$tab])){
                echo '<label>وضعیت مدرک<select name="document_status">';
                foreach(['expired'=>'منقضی','today'=>'امروز','next7'=>'تا ۷ روز','next15'=>'تا ۱۵ روز','next30'=>'تا ۳۰ روز','next60'=>'تا ۶۰ روز','next90'=>'تا ۹۰ روز','valid'=>'معتبر','missing'=>'فاقد تاریخ','invalid'=>'تاریخ نامعتبر','range'=>'بازه دلخواه','expired_range'=>'منقضی در بازه'] as $key=>$label)echo '<option value="'.e($key).'"'.($draftValue('document_status')===$key?' selected':'').'>'.e($label).'</option>';
                echo '</select></label><label>از تاریخ<input name="date_from" placeholder="۱۴۰۵/۰۹/۰۱" value="'.e($draftValue('date_from')).'"></label><label>تا تاریخ<input name="date_to" placeholder="۱۴۰۵/۰۹/۳۰" value="'.e($draftValue('date_to')).'"></label><label>خطوط (اختیاری؛ خالی یعنی همه خطوط مجاز)<select name="lines[]" multiple size="5" aria-describedby="sms-document-lines-help">';
                sms_render_line_options(sms_line_catalog($company),$draftLines);
                echo '</select><small id="sms-document-lines-help">برای چندانتخابی در رایانه Ctrl یا Command را نگه دارید؛ در موبایل گزینه‌ها را جداگانه انتخاب کنید. فهرست فقط خطوط مجاز بانک رانندگان را نشان می‌دهد.</small></label><label>جستجوی مخاطب<input name="search" placeholder="نام، کد ملی، موبایل یا پلاک" value="'.e($draftValue('search')).'"></label><label>سابقه پیامک مرتبط<select name="sms_history"><option value="all"'.($draftValue('sms_history','all')==='all'?' selected':'').'>همه</option><option value="sent"'.($draftValue('sms_history')==='sent'?' selected':'').'>پذیرفته‌شده توسط ارائه‌دهنده</option><option value="delivered"'.($draftValue('sms_history')==='delivered'?' selected':'').'>تحویل‌شده</option><option value="not_sent"'.($draftValue('sms_history')==='not_sent'?' selected':'').'>فاقد سابقه ارسال تأییدشده</option></select></label><p class="wide muted">متغیرهای مدرک: {{document_type}}، {{document_number}}، {{expiry_date}}، {{remaining_days}}، {{expired_days}}.</p>';
            }else{
                echo '<label>نوع مخاطبان<select name="audience_mode" data-sms-audience-mode><option value="manual"'.($draftValue('audience_mode','manual')==='manual'?' selected':'').'>شماره‌های دستی</option>';
                if(can('customers.view'))echo '<option value="lines"'.($draftValue('audience_mode')==='lines'?' selected':'').'>خطوط تاکسیرانی</option><option value="search"'.($draftValue('audience_mode')==='search'?' selected':'').'>نتایج جستجو</option><option value="all"'.($draftValue('audience_mode')==='all'?' selected':'').'>'.($registryGlobal?'تمام رانندگان بانک مرکزی و مشتریان شرکت':'همه تاکسیرانان ثبت‌شده شرکت').'</option>';
                echo '</select></label><label class="wide sy-sms-audience-field" data-sms-audience="manual">شماره همراه دستی (هر شماره یک خط)<textarea name="numbers" rows="4" maxlength="50000" inputmode="tel" autocomplete="off" dir="ltr">'.e($draftValue('numbers')).'</textarea></label>';
                if(can('customers.view')){
                    echo '<label class="sy-sms-audience-field" data-sms-audience="lines">خطوط تاکسیرانی<select name="lines[]" multiple size="5" aria-describedby="sms-lines-help">';
                    sms_render_line_options(sms_line_catalog($company),$draftLines);
                    echo '</select><small id="sms-lines-help">برای چندانتخابی در رایانه Ctrl یا Command را نگه دارید؛ در موبایل گزینه‌ها را جداگانه انتخاب کنید. فهرست فقط خطوط مجاز را نشان می‌دهد.</small></label><label class="sy-sms-audience-field" data-sms-audience="search">جستجوی مخاطبان<input name="search" placeholder="نام، کد ملی، همراه یا پلاک" value="'.e($draftValue('search')).'"></label>';
                }
            }
            echo '<label class="wide">شماره‌های مستثنا (اختیاری)<textarea name="excluded" rows="2" maxlength="50000" inputmode="tel" autocomplete="off" dir="ltr">'.e($draftValue('excluded')).'</textarea></label><label>قالب ذخیره‌شده<select name="template_id"><option value="">بدون قالب</option>';
            foreach($templates as $t)echo '<option value="'.e($t['id']).'"'.((string)$t['id']===$draftValue('template_id')?' selected':'').'>'.e($t['title']).'</option>';
            echo '</select></label><label class="wide">متن پیامک<textarea name="body" rows="5" maxlength="3000">'.e($draftValue('body')).'</textarea><small>در صورت انتخاب قالب، متن خالی از قالب خوانده می‌شود. متغیرهای مجاز: {{driver_name}}، {{mobile}}، {{company_name}}، {{line_name}}، {{today}}.</small></label>';
            if(can('sms.schedules.manage'))echo '<label>تاریخ ارسال (برای ارسال فوری خالی بگذارید)<input name="schedule_date" data-sms-schedule-date aria-describedby="sms-schedule-help" placeholder="۱۴۰۵/۰۹/۲۶" value="'.e($draftValue('schedule_date')).'"></label><label>ساعت ارسال<input type="time" step="60" name="schedule_time" data-sms-schedule-time aria-describedby="sms-schedule-help" dir="ltr" value="'.e($draftValue('schedule_time')).'"></label><p id="sms-schedule-help" class="wide sy-sms-schedule-help">برای ارسال فوری، تاریخ و ساعت را خالی بگذارید؛ ارسال زمان‌بندی‌شده به هر دو مقدار نیاز دارد.</p>';
            echo '<div class="wide"><button>اعتبارسنجی و پیش‌نمایش</button></div></form></section>';
        }elseif($tab==='templates'&&can('sms.templates.manage')){
            echo '<section class="card"><h2>قالب‌های اختصاصی شرکت</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_template"><label>عنوان<input name="title" required maxlength="160"></label><label class="wide">متن<textarea name="body" rows="4" required></textarea></label><button>ثبت قالب</button></form>';
            foreach(query('SELECT id,title,body FROM sms_templates WHERE company_id=? AND archived_at IS NULL ORDER BY title LIMIT 100',[$company])->fetchAll() as $t){
                echo '<div class="card"><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_template"><input type="hidden" name="template_id" value="'.e($t['id']).'"><label>عنوان<input name="title" value="'.e($t['title']).'" required></label><label class="wide">متن<textarea name="body" rows="3" required>'.e($t['body']).'</textarea></label><button>ذخیره</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="archive_template"><input type="hidden" name="template_id" value="'.e($t['id']).'"><button class="secondary">بایگانی</button></form></div>';
            }
            echo '</section>';
        }
    }
    if($tab==='history'){
    $scope=can('sms.reports.view')?'':' AND actor_id=?';
    $campaigns=query('SELECT id,title,kind,recipient_count,segment_count,scheduled_at,created_at FROM sms_campaigns WHERE company_id=?'.$scope.' ORDER BY id DESC LIMIT 50',can('sms.reports.view')?[$company]:[$company,$actor])->fetchAll();
    echo '<section class="card sy-sms-history" id="smsHistory"><h2>سوابق اخیر و وضعیت صف ارسال</h2><p class="muted">وضعیت هر پیام از صف و پاسخ ارائه‌دهنده نمایش داده می‌شود.</p><div class="table-wrap" tabindex="0" role="region" aria-label="جدول سوابق ارسال پیامک"><table><thead><tr><th>شماره عملیات</th><th>عنوان</th><th>زمان برنامه‌ریزی</th><th>گیرنده / بخش</th><th>وضعیت‌ها</th><th>اقدام‌ها</th></tr></thead><tbody>';
    $statusMap=[];$retryableMap=[];$labels=sms_status_labels();$recoveryReady=sms_recovery_ready();
    if($campaigns){$ids=array_column($campaigns,'id');$retryExpr=$recoveryReady?",SUM(status='failed' AND ((failure_stage='preflight' AND send_attempted_at IS NULL) OR (failure_stage='provider_rejected' AND send_attempted_at IS NOT NULL AND provider_code>0))) retryable":'';foreach(query('SELECT campaign_id,status,COUNT(*) n'.$retryExpr.' FROM sms_queue WHERE company_id=? AND campaign_id IN ('.implode(',',array_fill(0,count($ids),'?')).') GROUP BY campaign_id,status',[$company,...$ids])->fetchAll() as $r){$statusMap[$r['campaign_id']][$r['status']]=$r['n'];if($r['status']==='failed'&&$recoveryReady)$retryableMap[$r['campaign_id']]=(int)$r['retryable'];}}
    foreach($campaigns as $c){
        echo '<tr><td>'.e(fa_digits($c['id'])).'</td><td>'.e($c['title']).'</td><td>'.e(jalali_datetime($c['scheduled_at'])).'</td><td>'.e(fa_digits($c['recipient_count'])).' / '.e(fa_digits($c['segment_count'])).'</td><td>';
        foreach($statusMap[$c['id']]??[] as $status=>$n)echo '<p>'.e($labels[$status]??$status).' : '.e(fa_digits($n)).'</p>';
        echo '</td><td>';
        echo '<button type="button" class="small secondary sy-sms-progress-open" data-sms-progress="'.(int)$c['id'].'">روند ارسال</button>';if(can('sms.reports.view'))echo '<a href="?page=sms_center&amp;export=report&amp;campaign_id='.(int)$c['id'].'">اکسل گزارش</a>';
        if(can('sms.send')&&!empty($statusMap[$c['id']]['queued']))echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="cancel"><input type="hidden" name="campaign_id" value="'.e($c['id']).'"><button class="small secondary">لغو ارسال‌نشده</button></form>';
        if(can('sms.send')&&!empty($retryableMap[$c['id']])&&$recoveryReady)echo '<p>ارسال‌های ناموفق قطعی (پیش‌بررسی یا رد صریح ارائه‌دهنده): '.e(fa_digits($retryableMap[$c['id']])).'</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="retry_preflight"><input type="hidden" name="campaign_id" value="'.e($c['id']).'"><label><input type="checkbox" name="confirm_retry" value="1" required> فقط خطاهای قطعی دوباره در صف قرار می‌گیرند؛ وضعیت نامشخص تکرار نمی‌شود.</label><button class="small secondary">تلاش دوباره</button></form>';
        echo '</td></tr>';
    }
    if(!$campaigns)echo '<tr><td colspan="6">هنوز ارسالی ثبت نشده است.</td></tr>';
    echo '</tbody></table></div><dialog class="sy-sms-progress" data-sms-progress-dialog aria-labelledby="sySmsProgressTitle"><div class="sy-sms-progress__head"><div><p class="sy-sms-progress__eyebrow">پیگیری زنده</p><h2 id="sySmsProgressTitle" data-sms-progress-title>وضعیت ارسال پیامک</h2></div><button type="button" class="secondary small" data-sms-progress-close aria-label="بستن پنجره">×</button></div><div class="sy-sms-progress__meter" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-sms-progress-meter><span data-sms-progress-bar></span></div><div class="sy-sms-progress__percent-row"><strong class="sy-sms-progress__percent" data-sms-progress-percent>۰٪</strong><span>ارسال پذیرفته‌شده از کل گیرندگان</span></div><div class="sy-sms-progress__stats"><article><span>ارسال‌شده</span><b data-sms-progress-sent>۰</b></article><article><span>باقی‌مانده</span><b data-sms-progress-remaining>۰</b></article><article><span>ناموفق</span><b data-sms-progress-failed>۰</b></article></div><p class="sy-sms-progress__state" role="status" aria-live="polite" data-sms-progress-state>در حال دریافت وضعیت…</p><div class="sy-sms-progress__actions" data-sms-progress-actions></div></dialog></section>';
    echo '<script src="assets/sms-center-progress.js?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/sms-center-progress.js')).'" defer></script>';
    }
}


/** Company reports stay tenant-scoped; the management-wide route exists only outside an impersonated company. */
function sms_reports_allowed():void {
    if(!can('sms.reports.view')&&!can('sms.send')){http_response_code(403);exit('دسترسی مجاز نیست');}
}
function sms_report_kinds():array{return ['normal'=>'عادی','excel'=>'اکسل','test'=>'آزمایشی','taxi_license'=>'پروانه تاکسیرانی','operation_license'=>'پروانه بهره‌برداری','insurance'=>'بیمه','inspection'=>'معاینه فنی'];}
function sms_report_filters(array $input):array {
    sms_reports_allowed();
    $global=is_super()&&!isset($_SESSION['selected_company']);
    $company=$global?0:tenant_id();$where=[];$args=[];
    $requested=$input['company_id']??'';
    if($requested!==''){
        $id=filter_var($requested,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$id||(!$global&&$id!==$company))throw new RuntimeException('شرکت خارج از محدوده گزارش است.');
        $company=$id;
    }
    if($company){$where[]='q.company_id=?';$args[]=$company;}
    if(!$global&&!can('sms.reports.view')){$where[]='c.actor_id=?';$args[]=(int)user()['id'];}
    $today=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $start=registry_reference_date($input['date_from']??(new DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d'));
    $end=registry_reference_date($input['date_to']??$today);
    if(!$start||!$end||$start>$end||(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days>366)throw new RuntimeException('بازه گزارش باید معتبر و حداکثر یک سال باشد.');
    $where[]='q.scheduled_at>=? AND q.scheduled_at<?';array_push($args,$start,(new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d'));
    $status=(string)($input['status']??'all');$kind=(string)($input['kind']??'all');
    if($status==='sent')$where[]="q.status IN ('accepted','delivered','delivery_failed')";
    elseif($status!=='all'){if(!isset(sms_status_labels()[$status]))throw new RuntimeException('وضعیت پیامک نامعتبر است.');$where[]='q.status=?';$args[]=$status;}
    if($kind!=='all'){if(!isset(sms_report_kinds()[$kind]))throw new RuntimeException('نوع پیامک نامعتبر است.');$where[]='c.kind=?';$args[]=$kind;}
    $phone=ascii_digits(trim((string)($input['mobile']??'')));
    if($phone!==''){if(!preg_match('/^[0-9]{3,11}$/D',$phone))throw new RuntimeException('شماره همراه یا پیش‌شماره باید ۳ تا ۱۱ رقم باشد.');$where[]='q.mobile LIKE ?';$args[]=$phone.'%';}
    $campaign=$input['campaign_id']??'';
    if($campaign!==''){$campaign=filter_var(ascii_digits((string)$campaign),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$campaign)throw new RuntimeException('شناسه عملیات نامعتبر است.');$where[]='c.id=?';$args[]=$campaign;}
    $page=filter_var($input['p']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]])?:1;
    return ['global'=>$global,'company'=>$company,'date_from'=>$start,'date_to'=>$end,'status'=>$status,'kind'=>$kind,'mobile'=>$phone,'campaign_id'=>$campaign,'page'=>$page,'where'=>implode(' AND ',$where),'args'=>$args];
}
function sms_report_from():string{return ' FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id AND c.company_id=q.company_id JOIN companies co ON co.id=q.company_id JOIN users u ON u.id=c.actor_id ';}
function sms_report_totals(array $f):array {
    $out=['total'=>0,'segments'=>0,'sent'=>0,'delivered'=>0,'failed'=>0];
    foreach(query('SELECT q.status,COUNT(*) n,COALESCE(SUM(q.segments),0) segments'.sms_report_from().'WHERE '.$f['where'].' GROUP BY q.status',$f['args'])->fetchAll() as $row){
        $n=(int)$row['n'];$out['total']+=$n;$out['segments']+=(int)$row['segments'];
        if(in_array($row['status'],['accepted','delivered','delivery_failed'],true))$out['sent']+=$n;
        if($row['status']==='delivered')$out['delivered']+=$n;
        if(in_array($row['status'],['failed','delivery_failed'],true))$out['failed']+=$n;
    }
    return $out;
}
function sms_report_rows(array $f,int $limit=50,int $offset=0,?int $beforeId=null):array {
    $limit=max(1,min(500,$limit));$offset=max(0,$offset);
    $select='SELECT q.id,q.mobile,q.message,q.status,q.segments,q.scheduled_at,q.send_attempted_at,q.finished_at,q.provider_id,q.failure_stage,c.id campaign_id,c.title,c.kind,co.name company_name,u.full_name actor_name';
    $where=$f['where'];$args=$f['args'];if($beforeId!==null){$where.=' AND q.id<?';$args[]=$beforeId;}
    return query($select.sms_report_from().'WHERE '.$where.' ORDER BY q.id DESC LIMIT '.$limit.' OFFSET '.$offset,$args)->fetchAll();
}
function sms_report_url(array $f,array $extra=[]):string {
    $q=['page'=>'sms_reports','date_from'=>$f['date_from'],'date_to'=>$f['date_to'],'status'=>$f['status'],'kind'=>$f['kind'],'mobile'=>$f['mobile'],'campaign_id'=>$f['campaign_id']];
    if($f['global']&&$f['company'])$q['company_id']=$f['company'];
    return '?'.http_build_query(array_merge($q,$extra));
}
function sms_report_export():never {
    if(!sms_queue_ready()||!sms_recovery_ready())throw new RuntimeException('ساختار گزارش پیامک آماده نیست.');
    $f=sms_report_filters($_GET);$total=sms_report_totals($f)['total'];
    if($total>50000)throw new RuntimeException('برای دریافت اکسل، بازه یا فیلترها را محدود کنید (حداکثر ۵۰ هزار پیامک).');
    $rows=static function()use($f):Generator{
        $before=null;$labels=sms_status_labels();$kinds=sms_report_kinds();$count=0;
        while($batch=sms_report_rows($f,500,0,$before)){
            foreach($batch as $r){
                if(++$count>50000)throw new RuntimeException('تعداد پیامک‌ها بیش از سقف خروجی است.');
                yield [$r['company_name'],$r['actor_name'],$r['campaign_id'],$r['title'],$kinds[$r['kind']]??$r['kind'],$r['mobile'],$r['message'],$labels[$r['status']]??$r['status'],$r['segments'],jalali_datetime($r['scheduled_at']),jalali_datetime($r['send_attempted_at']),jalali_datetime($r['finished_at']),$r['provider_id']??''];
                $before=(int)$r['id'];
            }
        }
    };
    export_excel_xlsx('sms-report',['شرکت','کاربر ارسال‌کننده','عملیات','عنوان','نوع','شماره همراه','متن پیامک','وضعیت','بخش','زمان برنامه‌ریزی','زمان تلاش ارسال','زمان نتیجه','شناسه ارائه‌دهنده'],$rows,[8]);
}
function render_sms_reports():void {
    sms_reports_allowed();echo '<section class="card"><h1>گزارش پیامک‌های ارسالی</h1></section>';
    if(!sms_queue_ready()||!sms_recovery_ready()){echo '<p class="notice">ساختار گزارش پیامک آماده نیست.</p>';return;}
    try{$f=sms_report_filters($_GET);}catch(Throwable $ex){echo '<p class="alert error">'.e(public_operation_error($ex)).'</p><a href="?page=sms_reports">بازنشانی فیلترها</a>';return;}
    $labels=sms_status_labels();$kinds=sms_report_kinds();$t=sms_report_totals($f);$pages=max(1,(int)ceil($t['total']/50));$current=min($pages,$f['page']);
    echo '<section class="card"><p class="muted">'.($f['global']?'گزارش مدیریت کل: پیامک‌های همه شرکت‌ها یا شرکت انتخابی':'گزارش پیامک‌های مجاز شرکت جاری').'</p><form method="get" class="form-grid"><input type="hidden" name="page" value="sms_reports">';
    if($f['global']){
        echo '<label>شرکت<select name="company_id"><option value="">همه شرکت‌ها</option>';
        foreach(query('SELECT id,name FROM companies ORDER BY name,id')->fetchAll() as $co)echo '<option value="'.e($co['id']).'"'.((int)$co['id']===$f['company']?' selected':'').'>'.e($co['name']).'</option>';
        echo '</select></label>';
    }
    echo '<label>از تاریخ برنامه‌ریزی<input name="date_from" required value="'.e(jalali_datetime($f['date_from'],true)).'"></label><label>تا تاریخ برنامه‌ریزی<input name="date_to" required value="'.e(jalali_datetime($f['date_to'],true)).'"></label><label>وضعیت<select name="status">';
    foreach(['all'=>'همه وضعیت‌ها','sent'=>'ارسال پذیرفته‌شده']+$labels as $key=>$label)echo '<option value="'.e($key).'"'.($f['status']===$key?' selected':'').'>'.e($label).'</option>';
    echo '</select></label><label>نوع پیامک<select name="kind">';
    foreach(['all'=>'همه انواع']+$kinds as $key=>$label)echo '<option value="'.e($key).'"'.($f['kind']===$key?' selected':'').'>'.e($label).'</option>';
    echo '</select></label><label>شماره همراه یا پیش‌شماره<input name="mobile" inputmode="numeric" maxlength="11" value="'.e(fa_digits($f['mobile'])).'"></label><label>شماره عملیات<input name="campaign_id" inputmode="numeric" value="'.e($f['campaign_id']).'"></label><div class="wide dialog-actions"><button>نمایش گزارش</button><a class="button-link secondary" href="?page=sms_reports">پاک کردن فیلترها</a><a class="button-link secondary" href="'.e(sms_report_url($f,['export'=>'xlsx'])).'">خروجی اکسل</a></div></form></section>';
    echo '<div class="stats">';
    foreach(['total'=>'کل پیامک‌ها','sent'=>'پذیرفته‌شده','delivered'=>'تحویل‌شده','failed'=>'ناموفق','segments'=>'کل بخش‌ها'] as $key=>$label)echo '<article class="stat"><span>'.e($label).'</span><b>'.e(fa_digits(number_format($t[$key]))).'</b></article>';
    echo '</div><section class="card"><div class="table-wrap" tabindex="0" role="region" aria-label="جدول گزارش پیامک"><table><thead><tr><th>شرکت / کاربر</th><th>عملیات</th><th>شماره همراه</th><th>متن</th><th>وضعیت</th><th>بخش</th><th>زمان برنامه‌ریزی</th><th>تلاش ارسال</th><th>زمان نتیجه</th><th>شناسه ارائه‌دهنده</th></tr></thead><tbody>';
    $rows=sms_report_rows($f,50,($current-1)*50);
    foreach($rows as $r)echo '<tr><td>'.e($r['company_name']).' / '.e($r['actor_name']).'</td><td>'.e(fa_digits($r['campaign_id'])).' — '.e($r['title']).' / '.e($kinds[$r['kind']]??$r['kind']).'</td><td dir="ltr">'.e(fa_digits($r['mobile'])).'</td><td>'.e($r['message']).'</td><td>'.e($labels[$r['status']]??$r['status']).'</td><td>'.e(fa_digits($r['segments'])).'</td><td>'.e(jalali_datetime($r['scheduled_at'])).'</td><td>'.e(jalali_datetime($r['send_attempted_at'])).'</td><td>'.e(jalali_datetime($r['finished_at'])).'</td><td>'.e($r['provider_id']??'—').'</td></tr>';
    if(!$rows)echo '<tr><td colspan="10">پیامکی با این فیلترها یافت نشد.</td></tr>';
    echo '</tbody></table></div><div class="dialog-actions"><span>صفحه '.e(fa_digits($current)).' از '.e(fa_digits($pages)).'</span>';
    if($current>1)echo '<a class="button-link secondary" href="'.e(sms_report_url($f,['p'=>$current-1])).'">صفحه قبل</a>';
    if($current<$pages)echo '<a class="button-link secondary" href="'.e(sms_report_url($f,['p'=>$current+1])).'">صفحه بعد</a>';
    echo '</div></section>';
}


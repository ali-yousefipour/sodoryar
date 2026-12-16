<?php
declare(strict_types=1);
function sms_center_post(string $action):never {
    $company=tenant_id();$actor=(int)user()['id'];
    if(!sms_queue_ready())throw new RuntimeException('ابتدا مهاجرت ۰۴۰ را اجرا کنید.');
    if($action==='save_reminder'){sms_reminder_save($company,$actor,$_POST);header('Location: ?page=sms_center&tab=reminders');exit;}
    if($action==='disable_reminder'){sms_reminder_disable($company,(int)($_POST['rule_id']??0));header('Location: ?page=sms_center&tab=reminders');exit;}
    if($action==='preview'){
        unset($_SESSION['sms_preview']);
        $_SESSION['sms_preview']=sms_build_preview($company,$actor,$_POST,$_FILES['sms_file']??[]);
        redirect('sms_center');
    }
    if($action==='discard'){unset($_SESSION['sms_preview']);redirect('sms_center');}
    if($action==='confirm'){
        $p=$_SESSION['sms_preview']??null;
        if(!$p||!hash_equals($p['request_key'],(string)($_POST['request_key']??'')))throw new RuntimeException('پیش‌نمایش معتبر نیست.');
        if($p['errors']&&($_POST['accept_invalid']??'')!=='1')throw new RuntimeException('حذف شماره‌های نامعتبر باید تأیید شود.');
        $id=sms_enqueue_preview($p,$company,$actor);unset($_SESSION['sms_preview']);
        redirect('sms_center','ارسال در صف پایدار ثبت شد؛ شماره عملیات: '.fa_digits((string)$id));
    }
    if($action==='cancel'){sms_cancel_campaign($company,$actor,(int)($_POST['campaign_id']??0));redirect('sms_center','پیامک‌های ارسال‌نشده لغو شدند.');}
    if($action==='save_template'){sms_template_save($company,$actor,$_POST);redirect('sms_center','قالب ذخیره شد.');}
    if($action==='archive_template'){sms_template_archive($company,(int)($_POST['template_id']??0));redirect('sms_center','قالب بایگانی شد.');}
    throw new RuntimeException('عملیات مرکز پیامک نامعتبر است.');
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
        $rows=query('SELECT mobile,message,segments,status,provider_id,started_at,finished_at FROM sms_queue WHERE company_id=? AND campaign_id=? ORDER BY id LIMIT 1001',[$company,$id])->fetchAll();
        if(count($rows)>1000)throw new RuntimeException('تعداد رکوردهای گزارش بیش از محدوده مجاز است.');
        $labels=sms_status_labels();
        export_excel_xlsx('sms-campaign-'.$id,['شماره همراه','متن','بخش','وضعیت','شناسه ارائه‌دهنده','شروع ارسال','نتیجه'],array_map(static fn($r)=>[fa_digits($r['mobile']),$r['message'],fa_digits($r['segments']),$labels[$r['status']]??$r['status'],fa_digits((string)$r['provider_id']),jalali_datetime($r['started_at']),jalali_datetime($r['finished_at'])],$rows));exit;
    }
}
function sms_status_labels():array{return ['queued'=>'در انتظار','processing'=>'در حال پردازش','accepted'=>'پذیرفته‌شده','delivered'=>'تحویل‌شده','delivery_failed'=>'تحویل‌ناموفق','failed'=>'خطای ارسال','unknown'=>'نامشخص','cancelled'=>'لغوشده'];}
function render_sms_center(int $company):void {
    sms_center_allowed();$actor=(int)user()['id'];
    echo '<section class="card"><h1>مرکز ارسال پیامک</h1><p class="muted">پیش‌نمایش و تأیید مستقل، ارسال با حساب همین شرکت و پیگیری صف.</p></section>';
    if(!sms_queue_ready()){echo '<div class="alert error">مهاجرت ۰۴۰ هنوز اجرا نشده است.</div>';return;}
    $s=sms_settings_public($company);
    echo '<section class="card"><p>حساب شرکت: '.e($s&&(int)$s['enabled']===1&&$s['connection_status']==='verified'?'فعال و تأییدشده':'آماده نیست').'</p><p class="muted">ارسال پس از تأیید در صف ثبت می‌شود. اجرای صف نیازمند فعال بودن Worker سرور است.</p>';
    if(can('sms.settings.view'))echo '<a href="?page=sms_settings">تنظیمات حساب</a>';
    echo '</section>';
    $p=$_SESSION['sms_preview']??null;
    if($p&&($p['company']!==$company||$p['actor']!==$actor||$p['expires']<time())){unset($_SESSION['sms_preview']);$p=null;}
    if($p){
        echo '<section class="card"><h2>تأیید نهایی ارسال</h2><div class="stats"><article class="stat"><span>گیرندگان</span><b>'.e(fa_digits(count($p['recipients']))).'</b></article><article class="stat"><span>کل بخش‌ها</span><b>'.e(fa_digits($p['segments'])).'</b></article><article class="stat"><span>نامعتبر</span><b>'.e(fa_digits(count($p['errors']))).'</b></article></div><p>زمان ثبت برای ارسال: '.e(jalali_datetime($p['scheduled_at'])).' | حساب: شرکت جاری (شناسه '.e(fa_digits($company)).')</p><div class="table-wrap"><table><thead><tr><th>شماره همراه</th><th>مخاطب و مدرک</th><th>متن نهایی</th><th>کدگذاری</th><th>بخش</th></tr></thead><tbody>';
        foreach($p['recipients'] as $r){$v=$r['display']??[];$meta=array_filter([$v['driver_name']??'',isset($v['national_code'])?fa_digits($v['national_code']):'',isset($v['vehicle_plate'])?fa_digits($v['vehicle_plate']):'',$v['line_name']??'',$v['document_type']??'',$v['document_number']??'',$v['expiry_date']??'',isset($v['last_sms'])?'آخرین ارسال: '.jalali_datetime($v['last_sms']):'']);echo '<tr><td>'.e(fa_digits($r['mobile'])).'</td><td>'.e(implode(' | ',$meta)).'</td><td>'.e($r['message']).'</td><td>'.e($r['encoding']).'</td><td>' .e(fa_digits($r['segments'])).'</td></tr>';}
        echo '</tbody></table></div><form method="post">'.csrf_field().'<input type="hidden" name="action" value="confirm"><input type="hidden" name="request_key" value="'.e($p['request_key']).'">';
        $estimate=sms_budget_estimate($company,(int)$p['segments']);
        echo '<p>سقف برآورد هزینه: '.($estimate===null?'تعرفه حداکثری تنظیم نشده است':e(fa_digits(number_format($estimate))).' ریال').'</p>';
        if($p['errors'])echo '<p><a href="?page=sms_center&amp;export=preview_errors">خروجی شماره‌های نامعتبر</a></p><label><input type="checkbox" name="accept_invalid" value="1" required> فقط گیرندگان معتبر ارسال شوند.</label>';
        echo '<button>تأیید و ثبت در صف ارسال</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="discard"><button class="secondary">انصراف</button></form></section>';
    }else{
        $tab=(string)($_GET['tab']??'normal');
        echo '<nav class="card sy-tabs" aria-label="مرکز پیامک"><a class="button-link secondary" href="?page=sms_center&amp;tab=normal">ارسال عادی</a><a class="button-link secondary" href="?page=sms_center&amp;tab=excel">لیست اکسل</a><a class="button-link secondary" href="?page=sms_center&amp;tab=templates">قالب‌ها</a><a class="button-link secondary" href="?page=sms_center&amp;tab=history">سوابق</a></nav>';
        if(can('sms.send')&&can('customers.view')){echo '<nav class="card sy-tabs">';foreach(REGISTRY_REFERENCE_LABELS as $key=>$label)if($key!=='vehicles')echo '<a class="button-link secondary" href="?page=sms_center&tab='.e($key).'">'.e($label).'</a> ';echo '</nav>';}
        if(can('sms.reminders.manage'))echo '<p><a class="button-link secondary" href="?page=sms_center&tab=reminders">یادآوری خودکار مدارک</a></p>';
        if($tab==='reminders'){render_sms_reminders($company);}
        elseif(can('sms.settings.manage')&&$tab==='test'){
            echo '<section class="card"><h2>ارسال پیامک آزمایشی</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="preview"><input type="hidden" name="kind" value="test"><label>شماره همراه آزمایشی<input name="numbers" required inputmode="tel" dir="ltr"></label><div class="wide"><button>پیش‌نمایش پیامک آزمایشی</button></div></form></section>';
        }elseif(can('sms.send')&&in_array($tab,['normal','excel','taxi_license','operation_license','insurance','inspection'],true)){
            $templates=query('SELECT id,title FROM sms_templates WHERE company_id=? AND archived_at IS NULL ORDER BY title LIMIT 100',[$company])->fetchAll();
            echo '<section class="card"><h2>'.($tab==='normal'?'ارسال پیامک عادی':($tab==='excel'?'ارسال به فهرست Excel / CSV':e(REGISTRY_REFERENCE_LABELS[$tab]))).'</h2><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="preview"><input type="hidden" name="kind" value="'.e($tab).'"><label class="wide">عنوان عملیات<input name="title" maxlength="160" required></label>';
            if($tab==='excel')echo '<label class="wide">فایل گیرندگان<input type="file" name="sms_file" accept=".xlsx,.csv" required><a href="?page=sms_center&amp;export=template">قالب نمونه</a></label>';
            elseif(isset(REGISTRY_REFERENCE_LABELS[$tab])){
                echo '<label>وضعیت مدرک<select name="document_status">';
                foreach(['expired'=>'منقضی','today'=>'امروز','next7'=>'تا ۷ روز','next15'=>'تا ۱۵ روز','next30'=>'تا ۳۰ روز','next60'=>'تا ۶۰ روز','next90'=>'تا ۹۰ روز','valid'=>'معتبر','missing'=>'فاقد تاریخ','invalid'=>'تاریخ نامعتبر','range'=>'بازه دلخواه','expired_range'=>'منقضی در بازه'] as $key=>$label)echo '<option value="'.e($key).'">'.e($label).'</option>';
                echo '</select></label><label>از تاریخ<input name="date_from" placeholder="۱۴۰۵/۰۹/۰۱"></label><label>تا تاریخ<input name="date_to" placeholder="۱۴۰۵/۰۹/۳۰"></label><label>خطوط (اختیاری)<select name="lines[]" multiple size="5">';
                foreach(query("SELECT DISTINCT line_area FROM customers WHERE company_id=? AND line_area IS NOT NULL AND line_area<>'' ORDER BY line_area LIMIT 500",[$company])->fetchAll(PDO::FETCH_COLUMN) as $line)echo '<option value="'.e($line).'">'.e($line).'</option>';
                echo '</select></label><label>جستجوی مخاطب<input name="search" placeholder="نام، کد ملی، موبایل یا پلاک"></label><label>سابقه پیامک مرتبط<select name="sms_history"><option value="all">همه</option><option value="sent">پذیرفته‌شده توسط ارائه‌دهنده</option><option value="delivered">تحویل‌شده</option><option value="not_sent">فاقد سابقه ارسال تأییدشده</option></select></label><p class="wide muted">متغیرهای مدرک: {{document_type}}، {{document_number}}، {{expiry_date}}، {{remaining_days}}، {{expired_days}}.</p>';
            }else{
                echo '<label>نوع مخاطبان<select name="audience_mode"><option value="manual">شماره‌های دستی</option>';
                if(can('customers.view'))echo '<option value="lines">خطوط شرکت</option><option value="search">نتایج جستجو</option><option value="all">همه تاکسیرانان ثبت‌شده شرکت</option>';
                echo '</select></label><label class="wide">شماره همراه دستی (هر شماره یک خط)<textarea name="numbers" rows="4"></textarea></label>';
                if(can('customers.view')){
                    echo '<label>خطوط تاکسیرانی<select name="lines[]" multiple size="5">';
                    foreach(query("SELECT DISTINCT line_area FROM customers WHERE company_id=? AND line_area IS NOT NULL AND line_area<>'' ORDER BY line_area LIMIT 500",[$company])->fetchAll(PDO::FETCH_COLUMN) as $line)echo '<option value="'.e($line).'">'.e($line).'</option>';
                    echo '</select></label><label>جستجوی مخاطبان<input name="search" placeholder="نام، کد ملی، همراه یا پلاک"></label>';
                }
            }
            echo '<label class="wide">شماره‌های مستثنا (اختیاری)<textarea name="excluded" rows="2"></textarea></label><label>قالب ذخیره‌شده<select name="template_id"><option value="">بدون قالب</option>';
            foreach($templates as $t)echo '<option value="'.e($t['id']).'">'.e($t['title']).'</option>';
            echo '</select></label><label class="wide">متن پیامک<textarea name="body" rows="5" maxlength="3000"></textarea><small>در صورت انتخاب قالب، متن خالی از قالب خوانده می‌شود. متغیرهای مجاز: {{driver_name}}، {{mobile}}، {{company_name}}، {{line_name}}، {{today}}.</small></label>';
            if(can('sms.schedules.manage'))echo '<label>تاریخ ارسال (اختیاری)<input name="schedule_date" placeholder="۱۴۰۵/۰۹/۲۶"></label><label>ساعت ارسال<input name="schedule_time" placeholder="۰۹:۰۰"></label>';
            echo '<div class="wide"><button>اعتبارسنجی و پیش‌نمایش</button></div></form></section>';
        }elseif($tab==='templates'&&can('sms.templates.manage')){
            echo '<section class="card"><h2>قالب‌های اختصاصی شرکت</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_template"><label>عنوان<input name="title" required maxlength="160"></label><label class="wide">متن<textarea name="body" rows="4" required></textarea></label><button>ثبت قالب</button></form>';
            foreach(query('SELECT id,title,body FROM sms_templates WHERE company_id=? AND archived_at IS NULL ORDER BY title LIMIT 100',[$company])->fetchAll() as $t){
                echo '<div class="card"><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_template"><input type="hidden" name="template_id" value="'.e($t['id']).'"><label>عنوان<input name="title" value="'.e($t['title']).'" required></label><label class="wide">متن<textarea name="body" rows="3" required>'.e($t['body']).'</textarea></label><button>ذخیره</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="archive_template"><input type="hidden" name="template_id" value="'.e($t['id']).'"><button class="secondary">بایگانی</button></form></div>';
            }
            echo '</section>';
        }
    }
    $scope=can('sms.reports.view')?'':' AND actor_id=?';
    $campaigns=query('SELECT id,title,kind,recipient_count,segment_count,scheduled_at,created_at FROM sms_campaigns WHERE company_id=?'.$scope.' ORDER BY id DESC LIMIT 50',can('sms.reports.view')?[$company]:[$company,$actor])->fetchAll();
    echo '<section class="card"><h2>سوابق اخیر و وضعیت ارسال</h2><div class="table-wrap"><table><thead><tr><th>عملیات</th><th>عنوان</th><th>زمان برنامه‌ریزی</th><th>گیرنده / بخش</th><th>وضعیت‌ها</th><th>عملیات</th></tr></thead><tbody>';
    $statusMap=[];$labels=sms_status_labels();
    if($campaigns){$ids=array_column($campaigns,'id');foreach(query('SELECT campaign_id,status,COUNT(*) n FROM sms_queue WHERE company_id=? AND campaign_id IN ('.implode(',',array_fill(0,count($ids),'?')).') GROUP BY campaign_id,status',[$company,...$ids])->fetchAll() as $r)$statusMap[$r['campaign_id']][$r['status']]=$r['n'];}
    foreach($campaigns as $c){
        echo '<tr><td>'.e(fa_digits($c['id'])).'</td><td>'.e($c['title']).'</td><td>'.e(jalali_datetime($c['scheduled_at'])).'</td><td>'.e(fa_digits($c['recipient_count'])).' / '.e(fa_digits($c['segment_count'])).'</td><td>';
        foreach($statusMap[$c['id']]??[] as $status=>$n)echo '<p>'.e($labels[$status]??$status).' : '.e(fa_digits($n)).'</p>';
        echo '</td><td>';
        if(can('sms.reports.view'))echo '<a href="?page=sms_center&amp;export=report&amp;campaign_id='.(int)$c['id'].'">اکسل گزارش</a>';
        if(can('sms.send')&&!empty($statusMap[$c['id']]['queued']))echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="cancel"><input type="hidden" name="campaign_id" value="'.e($c['id']).'"><button class="small secondary">لغو ارسال‌نشده</button></form>';
        echo '</td></tr>';
    }
    if(!$campaigns)echo '<tr><td colspan="6">هنوز ارسالی ثبت نشده است.</td></tr>';
    echo '</tbody></table></div></section>';
}

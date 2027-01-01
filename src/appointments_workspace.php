<?php
declare(strict_types=1);

function appointment_workspace_post(int $tenant,int $branch,int $actor,string $action): bool {
    if(in_array($action,['appointment_issue','appointment_next','appointment_action'],true)){
        $input=$_POST;
        if($action==='appointment_issue')$input['operation']='issue';
        elseif($action==='appointment_next')$input['operation']='next';
        $result=appointment_command($tenant,$branch,$actor,$input);
        $_SESSION['flash']=isset($result['number'])?'نوبت '.$result['number'].' صادر شد.':'عملیات نوبت ثبت شد.';
        return true;
    }
    if($action==='appointment_booth_save'){appointment_booth_save($tenant,$branch,(int)($_POST['user_id']??0),(string)($_POST['appointment_booth']??''));return true;}
    if($action==='appointment_display_save'){appointment_settings_save($tenant,$branch,$_POST);return true;}
    if($action==='appointment_sms_route'){
        require_admin();$code=ascii_digits(trim((string)($_POST['sms_code']??'')));$service=(int)($_POST['service_id']??0);$processor=(int)($_POST['actor_id']??0);
        if(!preg_match('/^[0-9]{4,8}$/D',$code)||!appointment_actor_valid($tenant,$branch,$processor)||!query('SELECT 1 FROM appointment_services WHERE id=? AND company_id=? AND branch_id=? AND is_active=1',[$service,$tenant,$branch])->fetchColumn())throw new RuntimeException('کد ۴ تا ۸ رقمی، خدمت و کاربر دارای دسترسی همین شعبه را انتخاب کنید.');
        $taken=query('SELECT branch_id,service_id FROM appointment_sms_routes WHERE company_id=? AND sms_code=?',[$tenant,$code])->fetch();
        if($taken&&((int)$taken['branch_id']!==$branch||(int)$taken['service_id']!==$service))throw new RuntimeException('این عدد به خدمت یا شعبه دیگری اختصاص دارد.');
        query('INSERT INTO appointment_sms_routes(company_id,branch_id,service_id,sms_code,actor_id,is_active) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE sms_code=VALUES(sms_code),actor_id=VALUES(actor_id),is_active=VALUES(is_active)',[$tenant,$branch,$service,$code,$processor,isset($_POST['is_active'])?1:0]);
        audit('appointment.sms_route',json_encode(['branch_id'=>$branch],JSON_THROW_ON_ERROR),$tenant);return true;
    }
    if($action==='appointment_sms_confirm'){
        require_permission('sms.settings.manage');
        sms_inbox_process($tenant,(int)($_POST['message_id']??0),$branch,(int)($_POST['service_id']??0));return true;
    }
    return false;
}
function appointment_form_fields(int $branch,string $action): string {
    return csrf_field().'<input type="hidden" name="branch_id" value="'.$branch.'"><input type="hidden" name="action" value="'.e($action).'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'">';
}
function appointment_service_options(array $services): string {
    $html='';foreach($services as $s)$html.='<option value="'.(int)$s['id'].'">'.e($s['title']).'</option>';return $html;
}
function appointment_workspace(int $tenant): void {
    $actor=(int)user()['id'];$branches=branch_choices($tenant,$actor);$branch=appointment_scope($tenant,$_GET['branch_id']??($branches[0]['id']??0));
    $services=query('SELECT id,title,queue_code FROM appointment_services WHERE company_id=? AND branch_id=? AND is_active=1 ORDER BY title',[$tenant,$branch])->fetchAll();
    $options=appointment_service_options($services);$booth=appointment_booth($tenant,$branch,$actor);
    $cfg=query('SELECT * FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetch();
    $rows=query("SELECT a.*,s.title service_title,CONCAT_WS(' ',v.first_name,v.last_name) visitor_name,v.driver_type FROM appointments a JOIN appointment_services s ON s.id=a.service_id AND s.company_id=a.company_id AND s.branch_id=a.branch_id LEFT JOIN appointment_visitors v ON v.id=a.visitor_id AND v.company_id=a.company_id AND v.branch_id=a.branch_id WHERE a.company_id=? AND a.branch_id=? AND a.queue_date=? AND a.status IN ('waiting','called','serving') ORDER BY FIELD(a.status,'serving','called','waiting'),a.id LIMIT 300",[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')])->fetchAll();
    $counts=query("SELECT SUM(status='waiting') waiting,SUM(status='called') called,SUM(status='serving') serving FROM appointments WHERE company_id=? AND branch_id=? AND queue_date=?",[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')])->fetch()?:[];
    echo '<link rel="stylesheet" href="assets/appointments.css?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/appointments.css')).'"><section class="appointment-page appointment-workspace"><header class="appointment-heading"><span>میز کار مراجعه‌کنندگان</span><h1>نوبت‌دهی شعبه</h1><p>صدور، فراخوان و ارائه خدمت؛ با حفظ حریم خصوصی مراجعه‌کننده</p><nav class="appointment-shortcuts" aria-label="بخش‌های نوبت‌دهی"><a href="#appointmentIssue">صدور نوبت</a><a href="#appointmentQueue">صف زنده</a><a href="#appointmentReports">گزارش عملکرد</a><a href="#appointmentSettings">تنظیمات شعبه</a></nav></header><form method="get" class="appointment-toolbar"><input type="hidden" name="page" value="appointments"><label>شعبه<select name="branch_id">';
    foreach($branches as $b)echo '<option value="'.(int)$b['id'].'"'.((int)$b['id']===$branch?' selected':'').'>'.e($b['name']).'</option>';
    echo '</select></label><button class="secondary">نمایش صف</button><a href="#appointmentReports">گزارش و خروجی اکسل</a><span class="appointment-my-booth">باجه شما: '.e($booth).'</span></form><div class="appointment-stats">';
    foreach(['waiting'=>'در انتظار','called'=>'فراخوان‌شده','serving'=>'در حال خدمت'] as $k=>$label)echo '<article><span>'.$label.'</span><strong data-queue-stat="'.$k.'">'.fa_digits((string)($counts[$k]??0)).'</strong></article>';
    echo '</div><div class="appointment-columns"><section class="card" id="appointmentIssue"><h2>صدور نوبت جدید</h2><form method="post" class="form-grid" data-appointment-person>'.appointment_form_fields($branch,'appointment_issue').'<label>خدمت<select name="service_id" required>'.$options.'</select></label><label>نوع صدور<select name="person_mode" data-person-mode><option value="anonymous">ناشناس</option><option value="identified">مراجعه‌کننده مشخص</option></select></label><div class="wide appointment-person" data-person-fields hidden><label>بانک اطلاعات<select name="driver_type"><option value="taxi">تاکسیرانی</option><option value="freight">حمل‌ونقل بار</option><option value="visitor">مراجعان قبلی شعبه</option></select></label><label>کد ملی<input name="national_code" inputmode="numeric" maxlength="10" autocomplete="off"></label><button type="button" class="secondary" data-person-search>جستجوی مراجعه‌کننده</button><p data-person-result role="status">کد ملی را وارد کنید.</p><button type="button" class="secondary" data-person-new hidden>ثبت مراجعه‌کننده جدید</button><input type="hidden" name="first_name"><input type="hidden" name="last_name"><input type="hidden" name="mobile"><dialog class="app-dialog" data-person-dialog><h2>ثبت مراجعه‌کننده جدید</h2><p>این پرونده برای نوبت‌دهی ثبت می‌شود و سابقه مالی ایجاد نمی‌کند.</p><label>نام<input data-person-first maxlength="100"></label><label>نام خانوادگی<input data-person-last maxlength="100"></label><label>همراه (اختیاری)<input data-person-mobile inputmode="tel" maxlength="11"></label><div class="dialog-actions"><button type="button" class="secondary" data-person-cancel>انصراف</button><button type="button" data-person-confirm>تأیید مشخصات</button></div></dialog></div><button'.(!$services?' disabled':'').'>صدور و افزودن به صف</button></form></section><section class="card appointment-call-card"><h2>فراخوان نفر بعدی</h2><p>صدا از پیجر اختصاصی شعبه پخش می‌شود.</p><form method="post" class="form-grid">'.appointment_form_fields($branch,'appointment_next').'<label>خدمت<select name="service_id"><option value="">همه خدمات</option>'.$options.'</select></label><label>شماره باجه<input name="booth" value="'.e($booth).'" maxlength="40" required></label><button>فراخوان نوبت بعدی</button></form>';
    if($cfg){$online=(bool)query('SELECT pager_seen_at>=NOW()-INTERVAL 60 SECOND FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetchColumn();echo '<aside class="appointment-pager-status"><strong>'.($online?'پیجر متصل است':'پیجر متصل نیست').'</strong><p>صدای پیجر را روی دستگاه بلندگوی شعبه آزمون کنید.</p><a class="button-link" href="?page=queue_pager&amp;token='.e($cfg['public_token']).'" target="_blank" rel="noopener">پیجر و آزمون صدا</a><a class="button-link secondary" href="?page=queue_public&amp;token='.e($cfg['public_token']).'" target="_blank" rel="noopener">نمایشگر عمومی</a></aside>';}
    echo '</section></div><section class="card" id="appointmentQueue"><div class="heading"><h2>صف فعال امروز</h2><span>'.fa_digits((string)count($rows)).' نوبت · برای تازه‌سازی «نمایش صف» را بزنید</span></div>';
    echo '<p data-appointment-live-status role="status">صف هر ۱۰ ثانیه تازه می‌شود؛ هنگام ویرایش عملیات، ردیف‌ها ثابت می‌مانند.</p><div data-appointment-live data-branch="'.$branch.'" data-csrf="'.e(csrf_token()).'">';
    if(!$rows)echo '<div class="appointment-empty">صف خالی است؛ نوبت دستی یا پیامکی جدید در این بخش نمایش داده می‌شود.</div>';
    else{echo '<div class="table-wrap"><table data-table-enhanced="true"><thead><tr><th>نوبت</th><th>مراجعه‌کننده</th><th>خدمت / روش صدور</th><th>وضعیت</th><th>اقدام</th></tr></thead><tbody>';
        foreach($rows as $r){echo '<tr><td>'.e(appointment_number_label($r['queue_number'])).'</td><td>'.e(trim($r['visitor_name']??'')?:'مراجعه‌کننده ناشناس').'</td><td>'.e($r['service_title']).'<small>'.($r['source']==='sms'?'پیامکی':'اپراتور').'</small></td><td>'.e(['waiting'=>'در انتظار','called'=>'فراخوان‌شده','serving'=>'در حال خدمت'][$r['status']]).'</td><td><form method="post">'.appointment_form_fields($branch,'appointment_action').'<input type="hidden" name="appointment_id" value="'.(int)$r['id'].'"><label>باجه<input name="booth" value="'.e($r['booth']?:$booth).'" required maxlength="40"></label>';
            foreach(['waiting'=>['call'=>'فراخوان','cancel'=>'لغو'],'called'=>['start'=>'شروع خدمت','recall'=>'فراخوان دوباره','noshow'=>'عدم حضور','return'=>'بازگشت به صف'],'serving'=>['complete'=>'اتمام خدمت']][$r['status']] as $op=>$label)echo '<button name="operation" value="'.$op.'">'.$label.'</button>';
            if($r['status']!=='serving')echo '<label>دلیل لغو / عدم حضور<input name="reason" maxlength="300" placeholder="برای لغو یا عدم حضور لازم است"></label>';echo '</form></td></tr>';
        }echo '</tbody></table></div>';
    }echo '</div></section>';
    appointment_report_workspace($tenant,$branch,$services);
    if(in_array(user()['role'],['company_admin','superadmin'],true))appointment_admin_workspace($tenant,$branch,$services,$cfg);
    echo '</section><script src="assets/appointments-workspace.js?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/appointments-workspace.js')).'" defer></script>';
}
function appointment_report_data(int $tenant,int $branch,array $input): array {
    $from=(string)($input['date_from']??date('Y-m-01'));$to=(string)($input['date_to']??date('Y-m-d'));
    foreach([$from,$to] as $v){$date=DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$date||$date->format('Y-m-d')!==$v)throw new RuntimeException('تاریخ گزارش معتبر نیست.');}
    if($from>$to||((strtotime($to)-strtotime($from))/86400)>366)throw new RuntimeException('بازه گزارش حداکثر یک سال باشد.');
    $params=[$tenant,$branch,$from,$to];$where='a.company_id=? AND a.branch_id=? AND a.queue_date BETWEEN ? AND ?';
    foreach(['service_id'=>'report_service','serving_by'=>'report_actor'] as $column=>$field){
        if(($input[$field]??'')!==''){$id=filter_var($input[$field],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new RuntimeException('فیلتر گزارش معتبر نیست.');$where.=' AND a.'.$column.'=?';$params[]=$id;}
    }
    $rows=query("SELECT a.id,a.queue_number,a.queue_date,a.status,a.source,a.created_at,a.called_at,a.serving_at,a.completed_at,a.booth,s.title service_title,CONCAT_WS(' ',v.first_name,v.last_name) visitor_name,u.full_name serving_name,TIMESTAMPDIFF(SECOND,a.created_at,(SELECT MIN(ev.created_at) FROM appointment_events ev WHERE ev.appointment_id=a.id AND ev.company_id=a.company_id AND ev.branch_id=a.branch_id AND ev.to_status='called')) wait_seconds,TIMESTAMPDIFF(SECOND,a.serving_at,a.completed_at) service_seconds FROM appointments a JOIN appointment_services s ON s.id=a.service_id AND s.company_id=a.company_id AND s.branch_id=a.branch_id LEFT JOIN appointment_visitors v ON v.id=a.visitor_id AND v.company_id=a.company_id AND v.branch_id=a.branch_id LEFT JOIN users u ON u.id=a.serving_by AND u.company_id=a.company_id WHERE ".$where.' ORDER BY a.id DESC LIMIT 10001',$params)->fetchAll();
    if(count($rows)>10000)throw new RuntimeException('بیش از ۱۰٬۰۰۰ نوبت؛ بازه یا فیلتر گزارش را محدود کنید.');
    return ['rows'=>$rows,'from'=>$from,'to'=>$to];
}
function appointment_report_export(int $tenant): never {
    require_permission('invoices.create');$branch=appointment_scope($tenant,$_GET['branch_id']??null);
    if(!appointment_intake_ready())throw new RuntimeException('مهاجرت نوبت‌دهی آماده نیست.');
    $data=appointment_report_data($tenant,$branch,$_GET);$rows=[];
    foreach($data['rows'] as $r)$rows[]=[$r['queue_number'],$r['queue_date'],$r['visitor_name']?:'مراجعه‌کننده',$r['service_title'],appointment_status_label($r['status']),$r['serving_name']?:'—',$r['booth']?:'—',$r['source']==='sms'?'پیامکی':'اپراتور',$r['created_at'],$r['serving_at']?:'',$r['completed_at']?:'',$r['wait_seconds']===null?'':round((int)$r['wait_seconds']/60,2),$r['service_seconds']===null?'':round((int)$r['service_seconds']/60,2)];
    audit('appointment.report.export',json_encode(['branch_id'=>$branch],JSON_THROW_ON_ERROR),$tenant);
    export_excel_xlsx('sodoryar-appointments',['شماره نوبت','تاریخ','مراجعه‌کننده','خدمت','وضعیت','کاربر خدمت‌دهنده','باجه','روش صدور','زمان صدور','شروع خدمت','اتمام خدمت','انتظار (دقیقه)','مدت خدمت (دقیقه)'],$rows,[11,12]);
}
function appointment_status_label(string $status): string {return ['waiting'=>'در انتظار','called'=>'فراخوان‌شده','serving'=>'در حال خدمت','completed'=>'اتمام خدمت','no_show'=>'عدم حضور','cancelled'=>'لغوشده'][$status]??'نامشخص';}
function appointment_date_field(string $name,string $label,string $value): string {
    return '<label>'.e($label).'<span class="jalali-field"><input type="hidden" name="'.e($name).'" value="'.e($value).'" data-jalali-iso><button type="button" class="secondary jalali-picker-button" data-jalali-open>انتخاب تاریخ</button></span></label>';
}
function appointment_report_workspace(int $tenant,int $branch,array $services): void {
    echo '<section class="card" id="appointmentReports"><h2>گزارش مراجعه‌کنندگان و عملکرد باجه‌ها</h2><form method="get" class="form-grid"><input type="hidden" name="page" value="appointments"><input type="hidden" name="branch_id" value="'.$branch.'">'.appointment_date_field('date_from','از تاریخ',(string)($_GET['date_from']??date('Y-m-01'))).appointment_date_field('date_to','تا تاریخ',(string)($_GET['date_to']??date('Y-m-d'))).'<label>خدمت<select name="report_service"><option value="">همه خدمات</option>';
    foreach($services as $s)echo '<option value="'.(int)$s['id'].'"'.((int)($_GET['report_service']??0)===(int)$s['id']?' selected':'').'>'.e($s['title']).'</option>';
    echo '</select></label><label>کاربر خدمت‌دهنده<select name="report_actor"><option value="">همه کاربران</option>';
    $actors=query('SELECT DISTINCT u.id,u.full_name FROM appointments a JOIN users u ON u.id=a.serving_by AND u.company_id=a.company_id WHERE a.company_id=? AND a.branch_id=? ORDER BY u.full_name',[$tenant,$branch])->fetchAll();
    foreach($actors as $a)echo '<option value="'.(int)$a['id'].'"'.((int)($_GET['report_actor']??0)===(int)$a['id']?' selected':'').'>'.e($a['full_name']).'</option>';
    echo '</select></label><button>نمایش گزارش</button><button class="secondary" name="appointment_export" value="1">خروجی اکسل</button></form>';
    try{$data=appointment_report_data($tenant,$branch,$_GET);$rows=$data['rows'];$completed=count(array_filter($rows,static fn($r)=>$r['status']==='completed'));$wait=array_column(array_filter($rows,static fn($r)=>$r['wait_seconds']!==null),'wait_seconds');
        echo '<div class="appointment-stats"><article><span>تعداد مراجعه</span><strong>'.fa_digits((string)count($rows)).'</strong></article><article><span>خدمت تکمیل‌شده</span><strong>'.fa_digits((string)$completed).'</strong></article><article><span>میانگین انتظار (دقیقه)</span><strong>'.fa_digits((string)round($wait?array_sum($wait)/count($wait)/60:0,1)).'</strong></article></div><p>انتظار از صدور تا نخستین فراخوان محاسبه می‌شود. خروجی اکسل شامل تمام ردیف‌های بازه و کاربر شروع‌کنندهٔ خدمت است.</p><div class="table-wrap"><table><thead><tr><th>نوبت</th><th>خدمت</th><th>کاربر</th><th>وضعیت</th><th>انتظار (دقیقه)</th></tr></thead><tbody>';
        foreach(array_slice($rows,0,25) as $r)echo '<tr><td>'.e(appointment_number_label($r['queue_number'])).'</td><td>'.e($r['service_title']).'</td><td>'.e($r['serving_name']?:'—').'</td><td>'.e(appointment_status_label($r['status'])).'</td><td>'.($r['wait_seconds']===null?'—':fa_digits((string)round((int)$r['wait_seconds']/60,1))).'</td></tr>';
        echo '</tbody></table></div>';
    }catch(RuntimeException $e){echo '<p class="alert error">'.e($e->getMessage()).'</p>';}
    echo '</section>';
}
function appointment_admin_workspace(int $tenant,int $branch,array $services,array|false $cfg): void {
    $options=appointment_service_options($services);
    echo '<details class="card appointment-admin" id="appointmentSettings"><summary>تنظیم خدمات، پیامک، نمایشگر و پیجر</summary><div class="appointment-columns"><form method="post" class="form-grid">'.appointment_form_fields($branch,'appointment_service').'<h2>تعریف خدمت صف</h2><label>عنوان خدمت<input name="title" required maxlength="120"></label><label>کد شماره نوبت (لاتین)<input name="queue_code" pattern="[A-Za-z0-9]{1,6}" required maxlength="6"></label><button>افزودن خدمت</button></form><form method="post">'.appointment_form_fields($branch,'appointment_setup').'<h2>پیوند اختصاصی شعبه</h2><p>نمایش نام مراجعه‌کننده برای هر شعبه جداگانه تنظیم می‌شود؛ تلفن و کد ملی نمایش داده نمی‌شود.</p><button>ساخت یا بازیابی پیوندها</button></form></div>';
    if($cfg){echo '<form method="post" class="form-grid">'.appointment_form_fields($branch,'appointment_display_save').'<h2>طراحی نمایشگر و پیجر</h2><label>عنوان<input name="display_title" value="'.e($cfg['display_title']).'" maxlength="120" required></label><label>پیام پایین نمایشگر<input name="display_message" value="'.e($cfg['display_message']).'" maxlength="240"></label><label>رنگ‌بندی<select name="display_theme">';
        foreach(['teal'=>'سبز صدوریار','navy'=>'سرمه‌ای','light'=>'روشن','dark'=>'تیره','blue'=>'آبی'] as $k=>$v)echo '<option value="'.$k.'"'.($cfg['display_theme']===$k?' selected':'').'>'.$v.'</option>';
        echo '</select></label>';
        if(appointment_public_names_ready()){ $showPerson=(int)query('SELECT display_show_person FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetchColumn();echo '<label class="choice"><input type="checkbox" name="display_show_person" value="1"'.($showPerson?' checked':'').'>نمایش نام و نام خانوادگی در نمایشگر عمومی این شعبه</label><small>فقط نام نمایش داده می‌شود؛ تلفن و کد ملی عمومی نمی‌شوند.</small>'; }
        echo '<label>تعداد ستون‌ها<select name="display_columns">';for($column=1;$column<=4;$column++)echo '<option value="'.$column.'"'.((int)($cfg['display_columns']??3)===$column?' selected':'').'>'.fa_digits((string)$column).'</option>';echo '</select></label><label class="choice"><input type="checkbox" name="display_show_booth" value="1"'.(!empty($cfg['display_show_booth'])?' checked':'').'>نمایش باجه و نام کاربر</label><label>تعداد کارت‌ها<input type="number" min="1" max="12" name="display_count" value="'.(int)$cfg['display_count'].'"></label><label>روش پخش صوت<select name="audio_mode"><option value="recorded"'.($cfg['audio_mode']==='recorded'?' selected':'').'>صوت‌های فارسی ضبط‌شده</option><option value="speech"'.($cfg['audio_mode']==='speech'?' selected':'').'>گفتار فارسی مرورگر</option></select></label><button>ذخیره طراحی</button></form>';}
    echo '<hr><form method="post" class="form-grid">'.appointment_form_fields($branch,'appointment_sms_route').'<h2>کد پیامکی خدمت</h2><p class="wide">مراجعه‌کننده فقط عدد تعریف‌شده را به خط اختصاصی شرکت پیامک کند. هر عدد در شرکت به یک خدمت و شعبه اختصاص دارد.</p><label>خدمت<select name="service_id" required>'.$options.'</select></label><label>عدد پیامک<input name="sms_code" inputmode="numeric" minlength="4" maxlength="8" required></label><label>کاربر مسئول پردازش<select name="actor_id" required>';
    $actors=query("SELECT DISTINCT u.id,u.full_name FROM users u LEFT JOIN user_branch_assignments a ON a.user_id=u.id AND a.company_id=u.company_id AND a.branch_id=? AND a.is_active=1 WHERE u.company_id=? AND u.is_active=1 AND (u.role='company_admin' OR a.user_id IS NOT NULL) ORDER BY u.full_name",[$branch,$tenant])->fetchAll();
    foreach($actors as $a)echo '<option value="'.(int)$a['id'].'">'.e($a['full_name']).'</option>';
    echo '</select></label><label><input type="checkbox" name="is_active" checked>فعال</label><button>ذخیره کد پیامکی</button></form>';
    $routes=query('SELECT r.sms_code,r.is_active,s.title FROM appointment_sms_routes r JOIN appointment_services s ON s.id=r.service_id AND s.company_id=r.company_id AND s.branch_id=r.branch_id WHERE r.company_id=? AND r.branch_id=? ORDER BY r.sms_code',[$tenant,$branch])->fetchAll();
    foreach($routes as $r)echo '<p>عدد '.e($r['sms_code']).' ← '.e($r['title']).' · '.($r['is_active']?'فعال':'غیرفعال').'</p>';
    echo '<section class="appointment-booth-settings"><h2>باجه کاربران این شعبه</h2><p>شماره پیش‌فرض فراخوان هر کاربر را تعیین کنید. نام کاربر فراخوان‌کننده کنار باجه روی نمایشگر دیده می‌شود.</p><div class="appointment-columns">';
    foreach($actors as $a){$assigned=appointment_booth($tenant,$branch,(int)$a['id']);echo '<form method="post" class="form-grid">'.appointment_form_fields($branch,'appointment_booth_save').'<input type="hidden" name="user_id" value="'.(int)$a['id'].'"><label>باجه '.e($a['full_name']).'<input name="appointment_booth" inputmode="numeric" maxlength="4" value="'.e($assigned).'" required></label><button>ذخیره باجه کاربر</button></form>';}
    echo '</div></section>';
    echo '<p><a href="?page=sms_center&amp;tab=inbox">صندوق ورودی پیامک و پیام‌های نیازمند بررسی</a> · <a href="?page=branch_users">تعیین باجه کاربران در تخصیص شعب</a></p></details>';
}

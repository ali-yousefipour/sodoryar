<?php
declare(strict_types=1);

/** Branch-scoped appointment queue. All mutation entry points require the authenticated tenant and branch. */
function appointment_ready(): bool {
    static $ready=null;
    if ($ready===null) $ready=(int)query("SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('appointment_branch_settings','appointment_services','appointment_counters','appointment_issue_limits','appointments','appointment_events','appointment_call_events')")->fetchColumn()===7;
    return $ready;
}
function appointment_display_ready(): bool {
    static $ready=null;
    if($ready===null)$ready=(int)query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='appointment_branch_settings' AND COLUMN_NAME IN ('display_title','display_theme','display_columns','display_show_service','display_show_booth')")->fetchColumn()===5;
    return $ready;
}
function appointment_branch_ready(): bool {
    static $ready=null;
    if($ready===null)$ready=(int)query("SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('branches','user_branch_assignments')")->fetchColumn()===2;
    return $ready;
}
function appointment_scope(int $tenant,mixed $branch): int {
    if(!appointment_branch_ready()) throw new RuntimeException('ابتدا جدول شعبه و تخصیص کاربر را ایجاد کنید.');
    return branch_require($tenant,(int)user()['id'],$branch);
}
function appointment_public_branch(string $token): ?array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$token)) return null;
    return query('SELECT b.id branch_id,b.company_id FROM appointment_branch_settings s JOIN branches b ON b.id=s.branch_id AND b.company_id=s.company_id WHERE s.public_token=? AND b.is_active=1 LIMIT 1',[$token])->fetch() ?: null;
}
function appointment_issue(int $tenant,int $branch,int $actor,int $service): array {
    branch_require($tenant,$actor,$branch);
    if(!query('SELECT 1 FROM appointment_services WHERE id=? AND company_id=? AND branch_id=? AND is_active=1',[$service,$tenant,$branch])->fetchColumn())throw new RuntimeException('خدمت فعال همین شعبه را انتخاب کنید.');
    db()->beginTransaction();
    try {
        query('INSERT INTO appointment_issue_limits(company_id,branch_id,actor_id,window_started_at,request_count) VALUES(?,?,?,NOW(),1) ON DUPLICATE KEY UPDATE request_count=IF(window_started_at<DATE_SUB(NOW(),INTERVAL 1 MINUTE),1,request_count+1),window_started_at=IF(window_started_at<DATE_SUB(NOW(),INTERVAL 1 MINUTE),NOW(),window_started_at)',[$tenant,$branch,$actor]);
        $rate=(int)query('SELECT request_count FROM appointment_issue_limits WHERE company_id=? AND branch_id=? AND actor_id=? FOR UPDATE',[$tenant,$branch,$actor])->fetchColumn();
        db()->commit();
        if($rate>30)throw new RuntimeException('محدودیت صدور نوبت در این دقیقه تکمیل شده است؛ کمی بعد دوباره تلاش کنید.');
    } catch(Throwable $ex) { if(db()->inTransaction())db()->rollBack(); throw $ex; }
    db()->beginTransaction();
    try {
        $svc=query('SELECT id,title,queue_code FROM appointment_services WHERE id=? AND company_id=? AND branch_id=? AND is_active=1 FOR UPDATE',[$service,$tenant,$branch])->fetch();
        if(!$svc) throw new RuntimeException('خدمت فعال همین شعبه را انتخاب کنید.');
        $day=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        query('INSERT INTO appointment_counters(company_id,branch_id,service_id,queue_date,last_number) VALUES(?,?,?,?,0) ON DUPLICATE KEY UPDATE last_number=last_number',[$tenant,$branch,$service,$day]);
        $counter=query('SELECT last_number FROM appointment_counters WHERE company_id=? AND branch_id=? AND service_id=? AND queue_date=? FOR UPDATE',[$tenant,$branch,$service,$day])->fetch();
        $number=(int)$counter['last_number']+1;
        query('UPDATE appointment_counters SET last_number=? WHERE company_id=? AND branch_id=? AND service_id=? AND queue_date=?',[$number,$tenant,$branch,$service,$day]);
        $label=$svc['queue_code'].'-'.str_pad((string)$number,3,'0',STR_PAD_LEFT);
        query("INSERT INTO appointments(company_id,branch_id,service_id,queue_date,queue_number,status,created_by) VALUES(?,?,?,?,?,'waiting',?)",[$tenant,$branch,$service,$day,$label,$actor]);
        $id=(int)db()->lastInsertId();
        query("INSERT INTO appointment_events(company_id,branch_id,appointment_id,actor_id,from_status,to_status,reason) VALUES(?,?,?,?,NULL,'waiting','صدور دستی')",[$tenant,$branch,$id,$actor]);
        db()->commit();
        return ['id'=>$id,'number'=>$label];
    } catch(Throwable $ex) { if(db()->inTransaction())db()->rollBack(); throw $ex; }
}
function appointment_transition(int $tenant,int $branch,int $actor,int $id,string $action,string $booth,string $reason=''): void {
    branch_require($tenant,$actor,$branch);
    $rules=['call'=>['waiting','called'],'start'=>['called','serving'],'complete'=>['serving','completed'],'noshow'=>['called','no_show'],'return'=>['called','waiting'],'cancel'=>['waiting','cancelled'],'recall'=>['called','called']];
    if(!isset($rules[$action])) throw new RuntimeException('عملیات نوبت نامعتبر است.');
    if(!preg_match('/^[\p{L}\p{N} _-]{1,40}$/u',$booth)) throw new RuntimeException('شماره یا نام باجه نامعتبر است.');
    if(in_array($action,['noshow','cancel'],true) && mb_strlen(trim($reason))<3) throw new RuntimeException('برای این تغییر، دلیل کوتاه لازم است.');
    db()->beginTransaction();
    try {
        $row=query('SELECT id,status FROM appointments WHERE id=? AND company_id=? AND branch_id=? FOR UPDATE',[$id,$tenant,$branch])->fetch();
        if(!$row || $row['status']!==$rules[$action][0]) throw new RuntimeException('نوبت در وضعیت فعلی قابل تغییر نیست.');
        $to=$rules[$action][1];
        query("UPDATE appointments SET status=?,booth=?,called_at=IF(?='called',NOW(),called_at),serving_at=IF(?='serving',NOW(),serving_at),completed_at=IF(?='completed',NOW(),completed_at) WHERE id=? AND company_id=? AND branch_id=?",[$to,$booth,$to,$to,$to,$id,$tenant,$branch]);
        query('INSERT INTO appointment_events(company_id,branch_id,appointment_id,actor_id,from_status,to_status,booth,reason) VALUES(?,?,?,?,?,?,?,?)',[$tenant,$branch,$id,$actor,$row['status'],$to,$booth,trim($reason)]);
        if(in_array($action,['call','recall'],true)) query('INSERT INTO appointment_call_events(company_id,branch_id,appointment_id,queue_number,booth) SELECT company_id,branch_id,id,queue_number,booth FROM appointments WHERE id=? AND company_id=? AND branch_id=?',[$id,$tenant,$branch]);
        db()->commit();
    } catch(Throwable $ex) { if(db()->inTransaction())db()->rollBack(); throw $ex; }
}
function appointment_handle(string $action,int $tenant): void {
    require_permission('invoices.create');
    $actor=(int)user()['id']; $branch=appointment_scope($tenant,$_POST['branch_id']??null);
    if($action==='appointment_service') {
        require_admin(); $title=trim((string)($_POST['title']??''));$code=strtoupper(trim((string)($_POST['queue_code']??'')));
        if(mb_strlen($title)<2||mb_strlen($title)>120||!preg_match('/^[A-Z0-9]{1,6}$/D',$code))throw new RuntimeException('نام خدمت یا کد صف نامعتبر است.');
        query('INSERT INTO appointment_services(company_id,branch_id,title,queue_code,created_by) VALUES(?,?,?,?,?)',[$tenant,$branch,$title,$code,$actor]); return;
    }
    if($action==='appointment_issue') { $out=appointment_issue($tenant,$branch,$actor,(int)($_POST['service_id']??0));$_SESSION['flash']='نوبت '. $out['number'].' صادر شد.'; return; }
    if($action==='appointment_next') {
        $booth=trim((string)($_POST['booth']??''));if(!preg_match('/^[\p{L}\p{N} _-]{1,40}$/u',$booth))throw new RuntimeException('شماره یا نام باجه نامعتبر است.');
        db()->beginTransaction();try{$next=query("SELECT id FROM appointments WHERE company_id=? AND branch_id=? AND queue_date=? AND status='waiting' ORDER BY id LIMIT 1 FOR UPDATE",[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')])->fetch();if(!$next)throw new RuntimeException('نوبت در انتظار وجود ندارد.');$id=(int)$next['id'];query("UPDATE appointments SET status='called',booth=?,called_at=NOW() WHERE id=? AND company_id=? AND branch_id=? AND status='waiting'",[$booth,$id,$tenant,$branch]);query("INSERT INTO appointment_events(company_id,branch_id,appointment_id,actor_id,from_status,to_status,booth,reason) VALUES(?,?,?,?,'waiting','called',?,'فراخوان نوبت بعدی')",[$tenant,$branch,$id,$actor,$booth]);query('INSERT INTO appointment_call_events(company_id,branch_id,appointment_id,queue_number,booth) SELECT company_id,branch_id,id,queue_number,booth FROM appointments WHERE id=? AND company_id=? AND branch_id=?',[$id,$tenant,$branch]);db()->commit();return;}catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
    }
    if($action==='appointment_action') { appointment_transition($tenant,$branch,$actor,(int)($_POST['appointment_id']??0),(string)($_POST['operation']??''),trim((string)($_POST['booth']??'')),trim((string)($_POST['reason']??''))); return; }
    if($action==='appointment_display_settings') {
        require_admin();
        if(!appointment_display_ready())throw new RuntimeException('ابتدا migration شماره ۰۶۵ طراحی نمایشگر را اجرا کنید.');
        $title=trim((string)($_POST['display_title']??''));
        $theme=(string)($_POST['display_theme']??'dark');
        $columns=(int)($_POST['display_columns']??3);
        $showService=isset($_POST['display_show_service'])?1:0;
        $showBooth=isset($_POST['display_show_booth'])?1:0;
        if(mb_strlen($title)>120||!in_array($theme,['dark','light','blue'],true)||!in_array($columns,[1,2,3,4],true))throw new RuntimeException('تنظیمات نمایشگر معتبر نیست.');
        query('UPDATE appointment_branch_settings SET display_title=?,display_theme=?,display_columns=?,display_show_service=?,display_show_booth=? WHERE company_id=? AND branch_id=?',[$title,$theme,$columns,$showService,$showBooth,$tenant,$branch]);
        return;
    }
    if($action==='appointment_setup') {
        require_admin();
        query('INSERT INTO appointment_branch_settings(company_id,branch_id,public_token) VALUES(?,?,?) ON DUPLICATE KEY UPDATE company_id=VALUES(company_id)',[$tenant,$branch,bin2hex(random_bytes(32))]);
        return;
    }
    throw new RuntimeException('عملیات نوبت‌دهی نامعتبر است.');
}
function render_appointment_report(int $tenant,int $branch,array $services): void {
    $from=(string)($_GET['date_from']??date('Y-m-01'));$to=(string)($_GET['date_to']??date('Y-m-d'));
    $isDate=static function(string $value): bool {$date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $date!==false&&$date->format('Y-m-d')===$value;};
    echo '<h2>گزارش خدمت شعبه</h2><form method="get" class="form-grid"><input type="hidden" name="page" value="appointments"><input type="hidden" name="branch_id" value="'.$branch.'"><label>از تاریخ<input type="date" name="date_from" value="'.e($from).'"></label><label>تا تاریخ<input type="date" name="date_to" value="'.e($to).'"></label><label>خدمت<select name="report_service"><option value="">همه خدمات</option>';
    foreach($services as $service)echo '<option value="'.e((string)$service['id']).'"'.((string)($_GET['report_service']??'')===(string)$service['id']?' selected':'').'>'.e($service['title']).'</option>';
    echo '</select></label><button>گزارش</button></form>';
    if(!$isDate($from)||!$isDate($to)||$from>$to){echo '<p class="alert error">بازهٔ تاریخ گزارش معتبر نیست.</p>';return;}
    $serviceId=filter_var($_GET['report_service']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $sql="SELECT COUNT(*) issued,SUM(a.status='completed') completed,SUM(a.status='no_show') no_show,AVG(CASE WHEN a.called_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,a.created_at,a.called_at) END) wait_seconds,AVG(CASE WHEN a.completed_at IS NOT NULL AND a.serving_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,a.serving_at,a.completed_at) END) service_seconds FROM appointments a WHERE a.company_id=? AND a.branch_id=? AND a.queue_date BETWEEN ? AND ?";
    $params=[$tenant,$branch,$from,$to];
    if($serviceId!==false){if(!query('SELECT 1 FROM appointment_services WHERE id=? AND company_id=? AND branch_id=?',[(int)$serviceId,$tenant,$branch])->fetchColumn()){echo '<p class="alert error">خدمت انتخاب‌شده برای این شعبه معتبر نیست.</p>';return;}$sql.=' AND a.service_id=?';$params[]=(int)$serviceId;}
    $report=query($sql,$params)->fetch()?:[];echo '<div class="appointment-stats">';
    foreach(['issued'=>'صادرشده','completed'=>'خدمت‌شده','no_show'=>'عدم حضور','wait_seconds'=>'میانگین انتظار (دقیقه)','service_seconds'=>'میانگین خدمت (دقیقه)'] as $key=>$label){$value=in_array($key,['wait_seconds','service_seconds'],true)?(string)round((float)($report[$key]??0)/60,1):(string)($report[$key]??0);echo '<div><span>'.e($label).'</span><strong>'.fa_digits($value).'</strong></div>';}
    echo '</div>';
}
function render_appointments(int $tenant): void {
    require_permission('invoices.create');
    if(!appointment_ready()||!appointment_branch_ready()){echo '<section class="card"><h1>نوبت‌دهی مراجعین</h1><p class="alert">برای فعال‌شدن، مهاجرت ۰۶۲ و جدول‌های شعبه لازم است.</p></section>';return;}
    $actor=(int)user()['id'];$branches=branch_choices($tenant,$actor);$branch=appointment_scope($tenant,$_GET['branch_id']??($branches[0]['id']??0));
    $services=query('SELECT id,title,queue_code FROM appointment_services WHERE company_id=? AND branch_id=? AND is_active=1 ORDER BY title',[$tenant,$branch])->fetchAll();
    $rows=query('SELECT a.id,a.queue_number,a.status,a.booth,a.created_at,s.title service_title FROM appointments a JOIN appointment_services s ON s.id=a.service_id AND s.company_id=a.company_id AND s.branch_id=a.branch_id WHERE a.company_id=? AND a.branch_id=? AND a.queue_date=? AND a.status IN (\'waiting\',\'called\',\'serving\') ORDER BY FIELD(a.status,\'serving\',\'called\',\'waiting\'),a.id LIMIT 100',[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')])->fetchAll();
    $cfg=appointment_display_ready()?query('SELECT public_token,pager_seen_at,display_title,display_theme,display_columns,display_show_service,display_show_booth FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetch():query('SELECT public_token,pager_seen_at FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetch();
    $pagerOnline=$cfg&&$cfg['pager_seen_at']&&strtotime((string)$cfg['pager_seen_at'])>time()-60;
    $counts=query("SELECT SUM(status='waiting') waiting,SUM(status='called') called,SUM(status='serving') serving FROM appointments WHERE company_id=? AND branch_id=? AND queue_date=?",[$tenant,$branch,(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d')])->fetch() ?: [];
    echo '<link rel="stylesheet" href="assets/appointments.css?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/appointments.css')).'"><section class="card appointment-page"><header class="appointment-heading"><span>مدیریت مراجعه‌کنندگان شعبه</span><h1>نوبت‌دهی مراجعین</h1><p>صدور نوبت، فراخوان و پیگیری خدمت در یک فضای کاری</p></header><form method="get" class="form-grid"><input type="hidden" name="page" value="appointments"><label>شعبه<select name="branch_id">';foreach($branches as $b)echo '<option value="'.e((string)$b['id']).'"'.((int)$b['id']===$branch?' selected':'').'>'.e($b['name']).'</option>';echo '</select></label><button>نمایش صف</button></form><div class="appointment-stats">';foreach(['waiting'=>'در انتظار','called'=>'فراخوان‌شده','serving'=>'در حال خدمت'] as $k=>$label)echo '<div><span>'.$label.'</span><strong>'.fa_digits((string)($counts[$k]??0)).'</strong></div>';echo '</div><div class="appointment-columns"><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="appointment_issue"><input type="hidden" name="branch_id" value="'.$branch.'"><h2>صدور نوبت جدید</h2><p class="appointment-help">خدمت مراجعه‌کننده را انتخاب کنید؛ شماره به‌صورت خودکار صادر می‌شود.</p><label>خدمت<select name="service_id" required>';foreach($services as $s)echo '<option value="'.e((string)$s['id']).'">'.e($s['title']).'</option>';echo '</select></label><button'.(!$services?' disabled':'').'>صدور نوبت</button></form><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="appointment_next"><input type="hidden" name="branch_id" value="'.$branch.'"><h2>فراخوان نوبت بعدی</h2><p class="appointment-help">فراخوان صوتی از صفحهٔ پیجر شعبه پخش می‌شود. آزمون صدای پیجر را پیش از شروع کار انجام دهید.</p><label>باجه<input name="booth" value="۱" required></label><button>فراخوان نفر بعدی</button></form>';
    echo '</div>';
    if(in_array(user()['role'],['company_admin','superadmin'],true)){echo '<details class="appointment-admin"><summary>تنظیم خدمات صف و پیوند نمایشگر</summary><div class="appointment-columns"><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="appointment_service"><input type="hidden" name="branch_id" value="'.$branch.'"><h2>تعریف خدمت صف</h2><label>نام خدمت<input name="title" maxlength="120" required></label><label>کد کوتاه لاتین<input name="queue_code" maxlength="6" pattern="[A-Za-z0-9]{1,6}" required></label><button>افزودن خدمت</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="appointment_setup"><input type="hidden" name="branch_id" value="'.$branch.'"><button class="secondary">ساخت یا بازیابی پیوند نمایشگر و پیجر این شعبه</button></form></div></details>';}
    if($cfg&&appointment_display_ready()&&in_array(user()['role'],['company_admin','superadmin'],true)){echo '<details class="appointment-admin"><summary>طراحی نمایشگر عمومی و پیجر</summary><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="appointment_display_settings"><input type="hidden" name="branch_id" value="'.$branch.'"><label>عنوان نمایشگر<input name="display_title" maxlength="120" value="'.e((string)($cfg['display_title']??'')).'" placeholder="سامانه نوبت‌دهی"></label><label>قالب رنگی<select name="display_theme"><option value="dark"'.(($cfg['display_theme']??'dark')==='dark'?' selected':'').'>تیره</option><option value="light"'.(($cfg['display_theme']??'dark')==='light'?' selected':'').'>روشن</option><option value="blue"'.(($cfg['display_theme']??'dark')==='blue'?' selected':'').'>آبی</option></select></label><label>تعداد ستون نمایشگر<select name="display_columns">';foreach([1,2,3,4] as $n)echo '<option value="'.$n.'"'.((int)($cfg['display_columns']??3)===$n?' selected':'').'>'.fa_digits((string)$n).'</option>';echo '</select></label><label class="choice"><input type="checkbox" name="display_show_service" value="1"'.(!empty($cfg['display_show_service'])?' checked':'').'>نمایش نام خدمت</label><label class="choice"><input type="checkbox" name="display_show_booth" value="1"'.(!empty($cfg['display_show_booth'])?' checked':'').'>نمایش شماره باجه</label><button>ذخیره طراحی نمایشگر و پیجر</button></form></details>';}
    if($cfg)echo '<aside class="appointment-pager-status" role="status"><div><strong>'.($pagerOnline?'پیجر شعبه متصل است':'پیجر شعبه متصل نیست').'</strong><p>آنلاین‌بودن فقط اتصال را نشان می‌دهد. روی دستگاه پیجر، صدای فارسی را انتخاب و «آزمون و فعال‌سازی صدا» را بزنید.</p></div><a class="button-link" target="_blank" rel="noopener" href="?page=queue_pager&amp;token='.e($cfg['public_token']).'">بازکردن پیجر و آزمون صدا</a><a class="button-link secondary" target="_blank" rel="noopener" href="?page=queue_public&amp;token='.e($cfg['public_token']).'">نمایشگر عمومی</a></aside>';
    if(!$rows)echo '<div class="appointment-empty"><strong>صف فعال امروز خالی است</strong><p>برای شروع، از بخش «صدور نوبت جدید» یک نوبت صادر کنید.</p></div>';
    echo '<h2>صف فعال امروز</h2><p class="appointment-help">برای فراخوان، باجه را مشخص کنید. پس از مراجعه، «شروع خدمت» و در پایان «اتمام خدمت» را بزنید.</p><div class="table-wrap"><table><thead><tr><th>نوبت</th><th>خدمت</th><th>وضعیت</th><th>باجه</th><th>عملیات</th></tr></thead><tbody>';foreach($rows as $r){$labels=['waiting'=>'در انتظار','called'=>'فراخوانده‌شده','serving'=>'در حال خدمت'];echo '<tr><td>'.e($r['queue_number']).'</td><td>'.e($r['service_title']).'</td><td>'.e($labels[$r['status']]).'</td><td>'.e($r['booth']??'—').'</td><td><form method="post">'.csrf_field().'<input type="hidden" name="action" value="appointment_action"><input type="hidden" name="branch_id" value="'.$branch.'"><input type="hidden" name="appointment_id" value="'.e((string)$r['id']).'"><label>باجه <input name="booth" value="'.e($r['booth']??'۱').'"></label>';foreach(['waiting'=>['call'=>'فراخوان'],'called'=>['start'=>'شروع خدمت','recall'=>'فراخوان دوباره','noshow'=>'عدم حضور','return'=>'بازگشت به صف'],'serving'=>['complete'=>'اتمام خدمت']] [$r['status']] as $op=>$caption)echo '<button name="operation" value="'.e($op).'">'.e($caption).'</button>';echo '</form></td></tr>';}echo '</tbody></table></div>';render_appointment_report($tenant,$branch,$services);echo '</section>';
}
function appointment_public_api(): never {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
    $token=(string)($_GET['token']??'');$branch=appointment_public_branch($token);if(!$branch){http_response_code(404);echo '{}';exit;}
    $window=(int)($_SESSION['appointment_poll_window']??0);
    if(time()-$window>=60){$_SESSION['appointment_poll_window']=time();$_SESSION['appointment_poll_count']=0;}
    if((int)($_SESSION['appointment_poll_count']??0)>=30){http_response_code(429);header('Retry-After: 60');echo '{}';exit;}
    $_SESSION['appointment_poll_count']=(int)($_SESSION['appointment_poll_count']??0)+1;
    $after=max(0,(int)($_GET['after']??0));
    $data=query("SELECT c.id,c.queue_number,c.booth,'called' AS status FROM appointment_call_events c JOIN appointments a ON a.id=c.appointment_id AND a.company_id=c.company_id AND a.branch_id=c.branch_id WHERE c.company_id=? AND c.branch_id=? AND c.id>? AND c.created_at>=DATE_SUB(NOW(),INTERVAL 30 MINUTE) ORDER BY c.id ASC LIMIT 100",[$branch['company_id'],$branch['branch_id'],$after])->fetchAll();
    $current=query("SELECT a.queue_number AS number,a.booth,a.status,s.title AS service FROM appointments a JOIN appointment_services s ON s.id=a.service_id AND s.company_id=a.company_id AND s.branch_id=a.branch_id WHERE a.company_id=? AND a.branch_id=? AND a.status IN ('called','serving') AND a.called_at>=DATE_SUB(NOW(),INTERVAL 30 MINUTE) ORDER BY a.called_at DESC,a.id DESC LIMIT 6",[$branch['company_id'],$branch['branch_id']])->fetchAll();
    echo json_encode(['current'=>$current,'events'=>array_map(static fn($r)=>['id'=>(int)$r['id'],'number'=>$r['queue_number'],'booth'=>$r['booth'],'status'=>$r['status']],$data)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
}
function appointment_pager_heartbeat(): never {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){http_response_code(405);echo '{}';exit;}
    $token=(string)($_POST['token']??'');$device=(string)($_POST['device']??'');$branch=appointment_public_branch($token);
    if(!$branch||!preg_match('/^[a-f0-9]{32}$/D',$device)){http_response_code(404);echo '{}';exit;}
    $active=appointment_pager_claim((int)$branch['company_id'],(int)$branch['branch_id'],hash('sha256',$device));
    if(!$active){http_response_code(409);echo json_encode(['active'=>false,'error'=>'پیجر دیگری در این شعبه فعال است.'],JSON_UNESCAPED_UNICODE);exit;}
    echo '{"active":true}';exit;
}
function appointment_pager_claim(int $tenant,int $branch,string $deviceHash): bool {
    if(!preg_match('/^[a-f0-9]{64}$/D',$deviceHash))return false;
    query('UPDATE appointment_branch_settings SET pager_device_hash=IF(pager_device_hash IS NULL OR pager_seen_at IS NULL OR pager_seen_at<NOW()-INTERVAL 60 SECOND OR pager_device_hash=?,?,pager_device_hash),pager_seen_at=IF(pager_device_hash=?,NOW(),pager_seen_at) WHERE company_id=? AND branch_id=?',[$deviceHash,$deviceHash,$deviceHash,$tenant,$branch]);
    $row=query('SELECT pager_device_hash FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$tenant,$branch])->fetch();
    return $row&&hash_equals((string)$row['pager_device_hash'],$deviceHash);
}
function render_appointment_public(string $mode,string $token): void {
    $branch=appointment_public_branch($token);if(!$branch){http_response_code(404);echo 'پیوند نمایشگر معتبر نیست.';return;}
    $cursor=(int)query('SELECT COALESCE(MAX(id),0) FROM appointment_call_events WHERE company_id=? AND branch_id=?',[$branch['company_id'],$branch['branch_id']])->fetchColumn();
    $rows=query("SELECT a.queue_number,a.booth,a.status,s.title service_title FROM appointments a JOIN appointment_services s ON s.id=a.service_id AND s.company_id=a.company_id AND s.branch_id=a.branch_id WHERE a.company_id=? AND a.branch_id=? AND a.status IN ('called','serving') AND a.called_at>=DATE_SUB(NOW(),INTERVAL 30 MINUTE) ORDER BY a.called_at DESC,a.id DESC LIMIT 6",[$branch['company_id'],$branch['branch_id']])->fetchAll();
    $cfg=appointment_display_ready()?(query('SELECT display_title,display_theme,display_columns,display_show_service,display_show_booth FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$branch['company_id'],$branch['branch_id']])->fetch()?:[]):[];$theme=in_array($cfg['display_theme']??'dark',['dark','light','blue'],true)?$cfg['display_theme']:'dark';$columns=max(1,min(4,(int)($cfg['display_columns']??3)));$title=trim((string)($cfg['display_title']??''))?:($mode==='pager'?'پیجر صوتی شعبه':'وضعیت نوبت‌های شعبه');
    echo '<main data-queue-cursor="'.$cursor.'" class="queue-public queue-theme-'.e($theme).' queue-columns-'.(int)$columns.'" data-queue-token="'.e($token).'" data-queue-mode="'.e($mode).'" data-show-service="'.(!empty($cfg['display_show_service'])?'1':'0').'" data-show-booth="'.(!empty($cfg['display_show_booth'])?'1':'0').'"><h1>'.e($title).'</h1><p data-queue-connection role="status">در حال اتصال…</p><section class="queue-sound-panel" data-queue-sound-controls><h2>راه‌اندازی پیجر صوتی</h2><p>این صفحه باید روی دستگاه متصل به بلندگوی شعبه باز بماند. صدا فقط پس از آزمون موفق فعال می‌شود.</p><label>صدای فارسی<select data-queue-voice aria-label="صدای فارسی پیجر"></select></label><p data-queue-audio role="status">صدا فعال نیست؛ ابتدا آزمون صدا را اجرا کنید.</p><div class="queue-sound-actions"><button type="button" data-queue-enable>آزمون و فعال‌سازی صدا</button><button type="button" data-queue-retry hidden>پخش فراخوان‌های معوق</button></div><p data-queue-pending aria-live="polite"></p></section><div class="queue-current">';foreach($rows as $r){echo '<article><strong>'.e($r['queue_number']).'</strong>';if(!empty($cfg['display_show_service']))echo '<span>'.e($r['service_title']).'</span>';if(!empty($cfg['display_show_booth']))echo '<span>باجه '.e($r['booth']??'—').'</span>';echo '<span>'.($r['status']==='serving'?'در حال خدمت':'لطفاً مراجعه کنید').'</span></article>';}echo '</div><div data-queue-latest aria-live="polite"></div></main><script src="assets/appointments.js?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/appointments.js')).'" defer></script>';
}

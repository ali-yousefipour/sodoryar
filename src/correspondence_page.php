<?php
declare(strict_types=1);
function correspondence_user_options(string $scope):array {
    $company=correspondence_scope_company($scope);
    return $company===null?query("SELECT id,full_name FROM users WHERE role='superadmin' AND is_active=1 ORDER BY full_name LIMIT 500")->fetchAll():query('SELECT id,full_name FROM users WHERE company_id=? AND is_active=1 ORDER BY full_name LIMIT 500',[$company])->fetchAll();
}
function correspondence_select_users(array $users,string $name,bool $multiple=true,array $selected=[]):void {
    echo '<select name="'.e($name).($multiple?'[]':'').'" '.($multiple?'multiple size="5"':'').'>';
    foreach($users as $u)echo '<option value="'.(int)$u['id'].'" '.(in_array((int)$u['id'],$selected,true)?'selected':'').'>'.e($u['full_name']).'</option>';
    echo '</select>';
}
function correspondence_composer_access_map(array $users):array {
    $ids=array_values(array_unique(array_filter(array_map(static fn($u)=>(int)($u['id']??0),$users),static fn($id)=>$id>0)));
    if(!$ids)return [];
    $roleJoin='';$roleSelect='0 role_view,0 role_receive,0 role_confidential';
    if(company_roles_ready()){
        $roleJoin=' LEFT JOIN user_role_assignments a ON a.user_id=u.id AND a.company_id=u.company_id LEFT JOIN company_roles r ON r.id=a.role_id AND r.company_id=a.company_id AND r.is_active=1 LEFT JOIN company_role_permissions rp ON rp.role_id=r.id AND rp.company_id=r.company_id AND rp.permission_key IN (\'automation.view\',\'automation.receive\',\'automation.view_confidential\')';
        $roleSelect="MAX(rp.permission_key='automation.view') role_view,MAX(rp.permission_key='automation.receive') role_receive,MAX(rp.permission_key='automation.view_confidential') role_confidential";
    }
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $rows=query("SELECT u.id,u.company_id,u.role,c.is_active company_active,MAX(up.permission_key='automation.view') direct_view,MAX(up.permission_key='automation.receive') direct_receive,MAX(up.permission_key='automation.view_confidential') direct_confidential,".$roleSelect." FROM users u LEFT JOIN companies c ON c.id=u.company_id LEFT JOIN user_permissions up ON up.user_id=u.id AND up.permission_key IN ('automation.view','automation.receive','automation.view_confidential')".$roleJoin.' WHERE u.id IN ('.$marks.') AND u.is_active=1 GROUP BY u.id,u.company_id,u.role,c.is_active',$ids)->fetchAll();
    $out=[];
    foreach($rows as $row){
        $companyId=$row['company_id']===null?null:(int)$row['company_id'];$role=(string)$row['role'];$active=$companyId===null||((int)$row['company_active']===1);
        $view=(int)($row['direct_view']??0)===1||(int)($row['role_view']??0)===1;
        $receive=$role==='company_admin'||($role==='operator'&&$view&&((int)($row['direct_receive']??0)===1||(int)($row['role_receive']??0)===1));
        if($role==='superadmin')$receive=true;
        $confidential=$role==='company_admin'||$role==='superadmin'||($receive&&$view&&((int)($row['direct_confidential']??0)===1||(int)($row['role_confidential']??0)===1));
        $out[(int)$row['id']]=['company_id'=>$companyId,'role'=>$role,'active'=>$active,'receive'=>$active&&$receive,'confidential'=>$active&&$confidential];
    }
    return $out;
}
function correspondence_button(int $id,string $action,string $label):void {
    echo '<form method="post" class="inline-form correspondence-inline-action">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><button class="'.($action==='issue'?'':'secondary').'" name="action" value="'.e($action).'">'.e($label).'</button></form>';
}
function correspondence_message_render(string $scope,int $uid,string $box,int $messageId=0):void {
    if($box==='new_message'){
        require_permission('automation.send_internal');
        $users=correspondence_user_options($scope);$access=correspondence_composer_access_map($users);$options=[];
        foreach($users as $u){$recipientId=(int)$u['id'];$a=$access[$recipientId]??null;$same=$scope==='global'?($a&&$a['role']==='superadmin'):($a&&(int)($a['company_id']??0)===(int)correspondence_scope_company($scope));if($same&&$a['receive'])$options[$recipientId]=$u['full_name'];}
        echo '<section class="card correspondence-message-compose"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">پیام مستقل از نامه رسمی</span><h2>ارسال پیام داخلی</h2></div><p class="muted">پیام برای کارکنان مجاز همین محدوده سازمانی ارسال می‌شود و شماره دبیرخانه نمی‌گیرد.</p></div><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="message_send"><label class="wide">گیرندگان<select name="to[]" multiple size="8" required data-correspondence-recipient-list>';foreach($options as $recipientId=>$name)echo '<option value="'.(int)$recipientId.'">'.e($name).'</option>';echo '</select><small>برای انتخاب چند نفر، کلید Ctrl یا Command را نگه دارید.</small></label><label class="wide">موضوع<input name="subject" maxlength="250" required></label><label class="wide">متن پیام<textarea name="body" rows="9" maxlength="20000" required></textarea></label><div class="correspondence-form-actions"><button>ارسال پیام</button><a class="button-link secondary" href="?page=correspondence&amp;box=messages">بازگشت به صندوق پیام</a></div></form></section>';return;
    }
    if($messageId>0){
        $message=query('SELECT m.*,u.full_name sender_name,r.read_at recipient_read FROM correspondence_messages m JOIN users u ON u.id=m.sender_id LEFT JOIN correspondence_message_recipients r ON r.message_id=m.id AND r.scope_key=m.scope_key AND r.recipient_id=? WHERE m.id=? AND m.scope_key=? AND (m.sender_id=? OR r.recipient_id=?) LIMIT 1',[$uid,$messageId,$scope,$uid,$uid])->fetch();
        if(!$message){echo '<p class="notice" role="alert">پیام پیدا نشد یا در محدوده دسترسی شما نیست.</p>';return;}
        $isSender=(int)$message['sender_id']===$uid;
        if(!$isSender)query('UPDATE correspondence_message_recipients SET read_at=COALESCE(read_at,NOW()) WHERE message_id=? AND scope_key=? AND recipient_id=?',[$messageId,$scope,$uid]);
        echo '<section class="card correspondence-message-detail"><a class="correspondence-back" href="?page=correspondence&amp;box='.($isSender?'sent_messages':'messages').'">بازگشت به '.($isSender?'پیام‌های ارسالی':'صندوق پیام').'</a><span class="correspondence-eyebrow">'.($isSender?'پیام ارسالی':'پیام دریافتی').'</span><h2>'.e($message['subject']).'</h2><p class="correspondence-message-meta">فرستنده: '.e($message['sender_name']).' · '.e(jalali_datetime($message['created_at'])).'</p>';
        if($isSender){$recipients=query('SELECT u.full_name FROM correspondence_message_recipients r JOIN users u ON u.id=r.recipient_id WHERE r.message_id=? AND r.scope_key=? ORDER BY u.full_name LIMIT 100',[$messageId,$scope])->fetchAll(PDO::FETCH_COLUMN);echo '<p class="correspondence-message-meta">گیرندگان: '.e(implode('، ',$recipients)).'</p>';}
        echo '<div class="correspondence-message-body">'.nl2br(e($message['body'])).'</div></section>';return;
    }
    $sent=$box==='sent_messages';
    if($sent){$where='m.scope_key=? AND m.sender_id=?';$params=[$scope,$uid];$count=(int)query('SELECT COUNT(*) FROM correspondence_messages m WHERE '.$where,$params)->fetchColumn();$rows=query('SELECT m.id,m.subject,m.body,m.created_at,u.full_name sender_name,(SELECT COUNT(*) FROM correspondence_message_recipients r WHERE r.message_id=m.id AND r.scope_key=m.scope_key) recipient_count,NULL read_at FROM correspondence_messages m JOIN users u ON u.id=m.sender_id WHERE '.$where.' ORDER BY m.created_at DESC,m.id DESC LIMIT 50',$params)->fetchAll();}
    else{$where='r.scope_key=? AND r.recipient_id=?';$params=[$scope,$uid];$count=(int)query('SELECT COUNT(*) FROM correspondence_messages m JOIN correspondence_message_recipients r ON r.message_id=m.id AND r.scope_key=m.scope_key WHERE '.$where,$params)->fetchColumn();$rows=query('SELECT m.id,m.subject,m.body,m.created_at,u.full_name sender_name,1 recipient_count,r.read_at FROM correspondence_messages m JOIN correspondence_message_recipients r ON r.message_id=m.id AND r.scope_key=m.scope_key JOIN users u ON u.id=m.sender_id WHERE '.$where.' ORDER BY m.created_at DESC,m.id DESC LIMIT 50',$params)->fetchAll();}
    echo '<section class="card correspondence-message-list"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">ارتباطات داخلی سازمان</span><h2>'.($sent?'پیام‌های ارسالی':'صندوق پیام').'</h2></div><p class="muted">پیام‌های سازمانی از نامه‌های رسمی و شماره دبیرخانه جدا نگهداری می‌شوند.</p></div><div class="correspondence-message-toolbar"><span>مجموع '.e(fa_digits($count)).' پیام</span>'.(can('automation.send_internal')?'<a class="button-link" href="?page=correspondence&amp;box=new_message">+ پیام جدید</a>':'').'</div><div class="table-wrap correspondence-table-wrap"><table class="correspondence-table"><thead><tr><th>وضعیت</th><th>موضوع</th><th>'.($sent?'گیرندگان':'فرستنده').'</th><th>زمان</th></tr></thead><tbody>';
    foreach($rows as $row){$url='?'.e(http_build_query(['page'=>'correspondence','box'=>$box,'id'=>(int)$row['id']]));echo '<tr'.(!$sent&&!$row['read_at']?' class="is-unread"':'').'><td>'.($sent?'ارسالی':($row['read_at']?'خوانده‌شده':'خوانده‌نشده')).'</td><td><a class="correspondence-subject" href="'.$url.'">'.e($row['subject']).'</a></td><td>'.e($sent?fa_digits((int)$row['recipient_count']).' گیرنده':$row['sender_name']).'</td><td>'.e(jalali_datetime($row['created_at'])).'</td></tr>';}
    if(!$rows)echo '<tr><td colspan="4"><div class="correspondence-empty-state"><strong>پیامی در این صندوق نیست</strong><p>'.($sent?'پیام‌های ارسالی شما اینجا نمایش داده می‌شود.':'پیام دریافتی پس از ارسال در اینجا دیده می‌شود.').'</p></div></td></tr>';
    echo '</tbody></table></div>'.($count>50?'<p class="muted">۵۰ پیام اخیر نمایش داده شده است.</p>':'').'</section>';
}
function correspondence_attachment_templates_render(string $scope):void {
    require_permission('automation.view');
    echo '<section class="card correspondence-section-heading"><div><span class="correspondence-eyebrow">مدیریت فایل‌های پرکاربرد</span><h2>الگوهای پیوست</h2></div><p>فایل‌های تأییدشدهٔ سازمان را برای استفاده دوباره جست‌وجو و دریافت کنید.</p></section>';
    if(!correspondence_attachment_templates_ready()){
        echo '<section class="card"><p class="notice" role="status">زیرساخت الگوهای پیوست هنوز فعال نیست؛ برای راه‌اندازی کامل، مهاجرت ۰۵۵ لازم است.</p></section>';return;
    }
    $searchValue=$_GET['q']??'';$search=is_string($searchValue)?trim($searchValue):'';if(!preg_match('//u',$search))$search='';$search=mb_substr($search,0,100);
    echo '<section class="card correspondence-attachment-template-filter"><h3>فیلتر الگوها</h3><form method="get" class="form-grid"><input type="hidden" name="page" value="correspondence"><input type="hidden" name="box" value="attachment_templates"><label class="wide">عنوان یا نام فایل<input name="q" maxlength="100" value="'.e($search).'" autocomplete="off"></label><div class="correspondence-form-actions"><button>اعمال فیلتر</button><a class="button-link secondary" href="?page=correspondence&amp;box=attachment_templates">پاک کردن فیلتر</a></div></form></section>';
    if(can('automation.create'))echo '<section class="card"><h3>افزودن الگوی پیوست</h3><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="attachment_template_add"><label>عنوان الگو<input name="template_title" maxlength="120" required></label><label>فایل (PDF، DOCX، XLSX، PNG یا JPG)<input type="file" name="attachment_template" accept=".pdf,.docx,.xlsx,.png,.jpg,.jpeg" required></label><p class="wide muted">حداکثر حجم ۵ مگابایت؛ فایل پیش از ثبت از نظر نوع واقعی و تنظیم اسکن امنیتی بررسی می‌شود.</p><button>ثبت الگوی پیوست</button></form></section>';
    $company=correspondence_scope_company($scope);$where='t.scope_key=?';$args=[$company,$scope];if($search!==''){$where.=' AND (t.template_title LIKE ? OR t.original_name LIKE ?)';$args[]='%'.$search.'%';$args[]='%'.$search.'%';}
    $rows=query('SELECT t.id,t.template_title,t.original_name,t.mime_type,t.byte_size,t.created_at,u.full_name FROM correspondence_attachment_templates t LEFT JOIN users u ON u.id=t.created_by AND (u.company_id=? OR u.role=\'superadmin\') WHERE '.$where.' ORDER BY t.created_at DESC,t.id DESC LIMIT 100',$args)->fetchAll();
    echo '<section class="card correspondence-attachment-template-list"><h3>فهرست فایل‌های پیوست</h3><div class="table-wrap" tabindex="0" role="region" aria-label="فهرست الگوهای پیوست"><table><thead><tr><th>عنوان الگو</th><th>نام فایل</th><th>نوع و حجم</th><th>ثبت‌کننده</th><th>زمان ثبت</th><th>اقدام‌ها</th></tr></thead><tbody>';
    foreach($rows as $row){echo '<tr><td>'.e($row['template_title']).'</td><td>'.e($row['original_name']).'</td><td>'.e($row['mime_type']).' · '.e(fa_digits((int)ceil((int)$row['byte_size']/1024))).' کیلوبایت</td><td>'.e($row['full_name']??'کاربر غیرفعال').'</td><td>'.e(jalali_datetime($row['created_at'])).'</td><td><a class="button-link secondary small" href="?page=correspondence&amp;export=attachment_template&amp;template_id='.(int)$row['id'].'">دریافت فایل</a>'.(can('automation.create')?'<form method="post" class="inline-form">'.csrf_field().'<input type="hidden" name="action" value="attachment_template_delete"><input type="hidden" name="template_id" value="'.(int)$row['id'].'"><button class="small secondary">حذف</button></form>':'').'</td></tr>';}
    if(!$rows)echo '<tr><td colspan="6"><div class="correspondence-empty-state"><strong>الگویی پیدا نشد</strong><p>'.($search!==''?'فیلتر را تغییر دهید یا آن را پاک کنید.':'هنوز فایلی به فهرست الگوهای پیوست اضافه نشده است.').'</p></div></td></tr>';
    echo '</tbody></table></div>'.(count($rows)>=100?'<p class="muted">۱۰۰ الگوی اخیر نمایش داده شده است؛ برای محدودکردن فهرست از فیلتر استفاده کنید.</p>':'').'</section>';
}
function correspondence_login_history_render(string $scope):void {
    require_permission('activity.view');
    $today=new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran'));
    $defaultFrom=$today->modify('-30 days')->format('Y-m-d');$defaultTo=$today->format('Y-m-d');
    $fromValue=$_GET['from']??$defaultFrom;$toValue=$_GET['to']??$defaultTo;$fromRaw=is_string($fromValue)?$fromValue:$defaultFrom;$toRaw=is_string($toValue)?$toValue:$defaultTo;$from=null;$to=null;$error='';
    try{$from=correspondence_date($fromRaw);$to=correspondence_date($toRaw);if(!$from||!$to||$from>$to)throw new RuntimeException('بازه تاریخ نامعتبر است.');}
    catch(Throwable $e){$error='تاریخ شروع و پایان را به‌شکل معتبر وارد کنید؛ تاریخ شروع نباید پس از تاریخ پایان باشد.';}
    $tabValue=$_GET['tab']??'fields';$tab=is_string($tabValue)?$tabValue:'fields';if(!in_array($tab,['fields','results'],true))$tab='fields';$run=$tab==='results'&&($_GET['run']??'')==='1';
    echo '<section class="card correspondence-login-history"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">گزارش امنیتی</span><h2>تاریخچه ورود</h2></div><p>ورودهای موفق کاربران در محدوده سازمانی مجاز شما؛ اطلاعات شرکت‌های دیگر نمایش داده نمی‌شود.</p></div><nav class="correspondence-wizard-tabs" aria-label="مراحل گزارش ورود"><a href="?page=correspondence&amp;box=login_history&amp;tab=fields"'.($tab==='fields'?' aria-current="page"':'').'>فیلدهای گزارش</a><a href="?page=correspondence&amp;box=login_history&amp;tab=results&amp;run=1&amp;from='.rawurlencode($fromRaw).'&amp;to='.rawurlencode($toRaw).'"'.($tab==='results'?' aria-current="page"':'').'>نتیجه گزارش</a></nav>';
    echo '<form method="get" class="form-grid correspondence-login-history__filters"><input type="hidden" name="page" value="correspondence"><input type="hidden" name="box" value="login_history"><input type="hidden" name="tab" value="results"><input type="hidden" name="run" value="1"><label>از تاریخ<input name="from" inputmode="numeric" placeholder="۱۴۰۵/۰۹/۲۵" value="'.e($from?jalali_datetime($from,true):$fromRaw).'" required></label><label>تا تاریخ<input name="to" inputmode="numeric" placeholder="۱۴۰۵/۰۹/۲۷" value="'.e($to?jalali_datetime($to,true):$toRaw).'" required></label><div class="wide correspondence-form-actions"><button>ایجاد گزارش</button><a class="button-link secondary" href="?page=correspondence&amp;box=login_history">پاک کردن فیلتر</a></div></form>';
    if($error!=='')echo '<p class="notice" role="alert">'.e($error).'</p>';
    elseif($run){
        $company=correspondence_scope_company($scope);$where=$company===null?'l.company_id IS NULL':'l.company_id=?';$args=$company===null?[]:[$company];
        $toExclusive=(new DateTimeImmutable($to.' 00:00:00',new DateTimeZone('Asia/Tehran')))->modify('+1 day')->format('Y-m-d H:i:s');
        $args[]=$from.' 00:00:00';$args[]=$toExclusive;
        $rows=query("SELECT l.id,l.created_at,u.full_name FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id AND (u.company_id=l.company_id OR (l.company_id IS NULL AND u.role='superadmin')) WHERE ".$where." AND l.action='login' AND l.created_at>=? AND l.created_at<? ORDER BY l.created_at DESC,l.id DESC LIMIT 200",$args)->fetchAll();
        echo '<section class="correspondence-login-history__results" aria-labelledby="loginHistoryResults"><h3 id="loginHistoryResults">ورودهای موفق · '.e(jalali_datetime($from,true)).' تا '.e(jalali_datetime($to,true)).'</h3><div class="table-wrap" tabindex="0" role="region" aria-label="نتایج تاریخچه ورود"><table><thead><tr><th>کاربر</th><th>زمان ورود</th><th>نتیجه</th></tr></thead><tbody>';
        foreach($rows as $row)echo '<tr><td>'.e($row['full_name']??'کاربر غیرفعال').'</td><td>'.e(jalali_datetime($row['created_at'])).'</td><td><span class="correspondence-status correspondence-status--issued">ورود موفق</span></td></tr>';
        if(!$rows)echo '<tr><td colspan="3">در این بازه ورود موفقی ثبت نشده است.</td></tr>';
        echo '</tbody></table></div>'.(count($rows)>=200?'<p class="muted">۲۰۰ رخداد اخیر نمایش داده شده است؛ بازه را محدودتر کنید.</p>':'').'</section>';
    }
    echo '</section>';
}
function render_correspondence():void {
    require_permission('automation.view');
    if(!correspondence_ready()){echo '<section class="card sy-module-heading"><div><h1>اتوماسیون اداری</h1><p class="muted">مدیریت نامه‌ها و گردش مکاتبات</p></div></section><p class="notice" role="alert">برای فعال شدن اتوماسیون، مهاجرت‌های پایه اجرا نشده‌اند.</p>';return;}
    [$scope,$uid]=correspondence_context();$id=(int)($_GET['id']??0);$view=(string)($_GET['box']??'inbox');$parityReady=correspondence_parity_ready();$summary=correspondence_summary($scope,$uid);
    $labels=['draft'=>'پیش‌نویس','pending'=>'در انتظار تأیید','approved'=>'آماده صدور','issued'=>'صادرشده','voided'=>'باطل'];
    echo '<section class="card sy-module-heading correspondence-hero"><div class="correspondence-hero__identity"><span class="correspondence-hero__icon" aria-hidden="true">✉</span><div><span class="correspondence-eyebrow">گردش مکاتبات و پیگیری سازمانی</span><h1>اتوماسیون اداری</h1><p class="muted">نامه‌ها، ارجاع‌ها و پیام‌های داخلی را در یک کارتابل سازمان‌یافته مدیریت کنید.</p></div></div><div class="correspondence-hero__actions">';
    echo '<a class="button-link secondary" href="?page=correspondence&amp;box=dashboard">نمای کلی</a>';
    if(can('automation.create')&&$parityReady)echo '<a class="button-link" href="?page=correspondence&amp;box=new">+ ایجاد نامه</a>';
    if(can('automation.send_internal')&&$parityReady)echo '<a class="button-link secondary" href="?page=correspondence&amp;box=new_message">+ ارسال پیام</a>';
    if(!$parityReady)echo '<p class="correspondence-hero__notice" role="status">قابلیت‌های جدید اتوماسیون پس از اجرای مهاجرت ۰۵۴ فعال می‌شوند؛ کارتابل فعلی در دسترس است.</p>';
    echo '</div>';
    if((int)($summary['unread']??0)>0)echo '<p class="correspondence-hero__notice"><span aria-hidden="true">●</span> '.e(fa_digits((int)$summary['unread'])).' مورد خوانده‌نشده در کارتابل شماست.</p>';
    echo '</section>';
    $navTab=(string)($_GET['tab']??'types');
    if(!in_array($navTab,['types','templates','created'],true))$navTab='types';
    $navGroups=[
        ['label'=>'کارتابل','links'=>[
            'inbox'=>['کارتابل','?page=correspondence'],
            'actions'=>['در دست اقدام','?page=correspondence&amp;box=actions'],
            'followup'=>['پیگیری','?page=correspondence&amp;box=followup'],
        ]],
        ['label'=>'','links'=>[]],
        ['label'=>'','links'=>[
            'search'=>['جستجو','?page=correspondence&amp;box=search'],
            'archive'=>['بایگانی','?page=correspondence&amp;box=archive'],
            'trash'=>['نامه های حذف شده','?page=correspondence&amp;box=trash'],
            'attachment_templates'=>['الگوهای پیوست','?page=correspondence&amp;box=attachment_templates'],
        ]],
    ];
    if(can('automation.create')&&$parityReady)$navGroups[1]['links']['new']=['ایجاد نامه','?page=correspondence&amp;box=new'];
    if(can('automation.send_internal')&&$parityReady)$navGroups[1]['links']['new_message']=['ارسال پیغام','?page=correspondence&amp;box=new_message'];
    $navGroups[1]['links']+=['drafts'=>['پیش نویس','?page=correspondence&amp;box=drafts'],'sent'=>['نامه های ارسالی','?page=correspondence&amp;box=sent']];
    if(can('activity.view'))$navGroups[2]['links']['login_history']=['تاریخچه ورود','?page=correspondence&amp;box=login_history'];
    $navGroups[]=['label'=>'سایر پوشه‌ها','links'=>['unread'=>['خوانده‌نشده','?page=correspondence&amp;box=unread'],'pending'=>['در انتظار تأیید','?page=correspondence&amp;box=pending'],'overdue'=>['اقدامات معوق','?page=correspondence&amp;box=overdue'],'urgent'=>['فوری','?page=correspondence&amp;box=urgent'],'starred'=>['ستاره‌دار','?page=correspondence&amp;box=starred'],'notifications'=>['اعلان‌ها','?page=correspondence&amp;box=notifications']]];
    if(can('automation.create')&&$parityReady)$navGroups[3]['links']['letter_templates']=['الگوهای نامه','?page=correspondence&amp;box=new&amp;tab=templates'];
    $navGroups[]=['label'=>'بایگانی سازمانی','links'=>['organization_archive'=>['بایگانی سازمانی','?page=correspondence&amp;box=organization_archive']]];
    $navGroups[]=['label'=>'گزارش و تنظیمات','links'=>['dashboard'=>['داشبورد','?page=correspondence&amp;box=dashboard'],'verify'=>['استعلام اصالت','?page=correspondence&amp;box=verify']]];
    $settingsGroup=count($navGroups)-1;
    if($parityReady)$navGroups[]=['label'=>'ارتباطات داخلی','links'=>['messages'=>['صندوق پیام','?page=correspondence&amp;box=messages'],'sent_messages'=>['پیام‌های ارسالی','?page=correspondence&amp;box=sent_messages']]];
    if(can('automation.manage_registry'))$navGroups[$settingsGroup]['links']['registry']=['تنظیمات دبیرخانه','?page=correspondence&amp;box=registry'];
    if(can('automation.manage_organization'))$navGroups[$settingsGroup]['links']['organization']=['ساختار سازمانی','?page=correspondence&amp;box=organization'];
    $navBadges=['messages'=>(int)($summary['message_unread']??0),'unread'=>(int)($summary['unread']??0),'pending'=>(int)($summary['pending']??0)+(int)($summary['approved']??0),'drafts'=>(int)($summary['drafts']??0),'actions'=>(int)($summary['open_count']??0),'overdue'=>(int)($summary['overdue']??0),'urgent'=>(int)($summary['urgent']??0)];
    $navIconGlyphs=['inbox'=>'⌂','actions'=>'✓','followup'=>'↻','new'=>'＋','new_message'=>'✉','drafts'=>'▤','sent'=>'↗','search'=>'⌕','archive'=>'▱','trash'=>'⌫','attachment_templates'=>'▧','login_history'=>'◷','letter_templates'=>'▤','unread'=>'●','pending'=>'◷','overdue'=>'◷','urgent'=>'!','starred'=>'★','notifications'=>'◉','organization_archive'=>'▣','dashboard'=>'▦','verify'=>'✓','registry'=>'⚙','organization'=>'♧','messages'=>'✉','sent_messages'=>'↗'];
    echo '<nav class="card correspondence-nav" aria-label="بخش‌های اتوماسیون">';
    foreach($navGroups as $group){$label=(string)($group['label']??'');$links=(array)($group['links']??[]);echo '<div class="correspondence-nav__group">'.($label!==''?'<span class="correspondence-nav__label">'.e($label).'</span>':'').'<div class="correspondence-nav__links">';foreach($links as $key=>[$label,$href]){$badge=$navBadges[$key]??0;$current=($view===$key&&!($key==='new'&&$navTab==='templates'))||($key==='letter_templates'&&$view==='new'&&$navTab==='templates');echo '<a class="correspondence-nav__link" href="'.$href.'"'.($current?' aria-current="page"':'').' aria-label="'.e($label.($badge>0?'، '.$badge.' مورد':'')).'"><span class="correspondence-nav__icon" aria-hidden="true">'.e($navIconGlyphs[$key]??'•').'</span><span class="correspondence-nav__text">'.e($label).'</span>'.($badge>0?'<span class="correspondence-nav__badge">'.e(fa_digits($badge)).'</span>':'').'</a>';}echo '</div></div>';}
    echo '</nav>';
    if($view==='attachment_templates'){correspondence_attachment_templates_render($scope);return;}
    if($view==='login_history'){correspondence_login_history_render($scope);return;}
    if(in_array($view,['messages','sent_messages','new_message'],true)){if(!$parityReady){echo '<p class="notice" role="status">برای مرکز پیام، مهاجرت ۰۵۴ را اجرا کنید.</p>';return;}correspondence_message_render($scope,$uid,$view,$id);return;}
    if($view==='organization_archive'){correspondence_archive_render($scope,$uid);return;}
    if($view==='verify'){
        echo '<section class="card"><h2>استعلام اصالت و وضعیت نامه</h2><p>شناسه صرفاً کنترل ثبت سند در سامانه است و امضای دیجیتال قانونی محسوب نمی‌شود. تنها نامه‌های قابل دسترسی در کارتابل شما بررسی می‌شوند.</p><form method="get" class="form-grid"><input type="hidden" name="page" value="correspondence"><input type="hidden" name="box" value="verify"><label>شماره رسمی<input name="number" maxlength="100" required value="'.e($_GET['number']??'').'"></label><label>شناسه اصالت<input name="verification_code" maxlength="32" required value="'.e($_GET['verification_code']??'').'"></label><button>بررسی</button></form>';
        if(isset($_GET['verification_code'])){
            try{$v=correspondence_verify_lookup($scope,$uid,(string)$_GET['verification_code']);echo '<p role="status">'.($v?'ثبت سند تأیید شد؛ وضعیت: '.($v['status']==='issued'?'معتبر و صادرشده':'باطل‌شده').' — '.e(fa_digits($v['number'])):'سند قابل تأیید در کارتابل شما یافت نشد.').'</p>';}catch(RuntimeException $e){echo '<p class="notice">'.e($e->getMessage()).'</p>';}
        }
        echo '</section>';return;
    }
    if($view==='notifications'){correspondence_notice_render($scope,$uid);return;}
    if($view==='organization'){correspondence_org_render($scope);return;}
    if($view==='dashboard'){correspondence_render_summary($scope,$uid,$summary);return;}
    if($view==='registry'){
        require_permission('automation.manage_registry');$users=correspondence_user_options($scope);$r=query('SELECT * FROM correspondence_registries WHERE scope_key=?',[$scope])->fetch();
        echo '<section class="card"><h2>دبیرخانه</h2><form method="post">'.csrf_field().'<input type="hidden" name="action" value="registry"><label>مسئول دریافت نامه بین‌شرکتی';
        correspondence_select_users($users,'desk_user_id',false,$r?[(int)$r['desk_user_id']]:[]);
        echo '</label><label>پیشوند لاتین شماره نامه<input name="prefix" maxlength="24" required value="'.e($r['prefix']??'').'"></label><button>ذخیره</button></form></section>';return;
    }
    if($view==='new'&&!$parityReady){echo '<section class="card"><h2>ایجاد نامه موقتاً در دسترس نیست</h2><p>برای فعال‌شدن ویرایش جدید، مهاجرت ۰۵۴ را اجرا کنید. نامه‌های موجود در کارتابل همچنان قابل مشاهده‌اند.</p></section>';return;}
    if($view==='new'&&!$id&&($_GET['compose']??'')!=='1'){
        require_permission('automation.create');$tab=(string)($_GET['tab']??'types');if(!in_array($tab,['types','templates','created'],true))$tab='types';
        echo '<section class="card correspondence-compose-wizard"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">آغاز گردش مکاتبه</span><h2>ایجاد نامه</h2></div><p class="muted">ابتدا مسیر و شیوه تهیه را انتخاب کنید؛ نامه داخلی بدون شماره دبیرخانه است؛ نامه رسمی با شماره ثبت و تأیید صادر می‌شود.</p></div><nav class="correspondence-wizard-tabs" aria-label="مراحل ایجاد نامه">';
        foreach(['types'=>'نوع نامه','templates'=>'قالب‌های شخصی','created'=>'نامه‌های ایجادشده'] as $key=>$label)echo '<a href="?page=correspondence&amp;box=new&amp;tab='.$key.'"'.($tab===$key?' aria-current="page"':'').'>'.e($label).'</a>';
        echo '</nav>';
        if($tab==='types'){
            echo '<div class="correspondence-type-grid">';
            $choices=[];
            if(can('automation.send_internal')){$choices[]=['internal','typed','نامه داخلی','مکاتبه بین کارکنان همین سازمان؛ بدون شماره دبیرخانه.','✉'];$choices[]=['internal','scanned','نامه داخلی اسکن‌شده','نامه را ثبت کنید و تصویر اسکن‌شده را به‌عنوان پیوست اضافه کنید.','▧'];}
            if(can('automation.send_external')){$choices[]=['outgoing','typed','نامه رسمی ثبت‌شده','مکاتبه‌ای که باید در دبیرخانه شماره بگیرد و مسیر تأیید را طی کند.','↗'];$choices[]=['outgoing','scanned','نامه اسکن‌شده ثبت‌شده','سند اسکن‌شده را با شماره دبیرخانه و مسیر تأیید ثبت کنید.','▣'];}
            foreach($choices as [$kind,$mode,$title,$description,$icon])echo '<a class="correspondence-type-card" href="?page=correspondence&amp;box=new&amp;compose=1&amp;kind='.$kind.'&amp;mode='.$mode.'&amp;reply='.(int)($_GET['reply']??0).'"><span aria-hidden="true">'.$icon.'</span><strong>'.e($title).'</strong><p>'.e($description).'</p><small>انتخاب و ادامه ←</small></a>';
            if(!$choices)echo '<p class="notice">برای ایجاد نامه، مجوز ارسال داخلی یا ارسال بین‌سازمانی لازم است.</p>';
            echo '</div>';
        }elseif($tab==='templates'){
            $templates=correspondence_template_rows($scope,$uid);echo '<div class="correspondence-template-list">';
            foreach($templates as $template){echo '<article class="correspondence-template-card"><span class="correspondence-eyebrow">قالب شخصی</span><h3>'.e($template['title']).'</h3><p>'.e($template['description']?:$template['subject']).'</p><div>'.(can('automation.send_external')?'<a class="button-link" href="?page=correspondence&amp;box=new&amp;compose=1&amp;template_id='.(int)$template['id'].'&amp;kind=outgoing&amp;mode=typed">استفاده / ویرایش</a>':'').(can('automation.send_internal')?'<a class="button-link secondary" href="?page=correspondence&amp;box=new&amp;compose=1&amp;template_id='.(int)$template['id'].'&amp;kind=internal&amp;mode=typed">نامه داخلی</a>':'').'</div><form method="post">'.csrf_field().'<input type="hidden" name="template_id" value="'.(int)$template['id'].'"><button class="secondary small" name="action" value="template_delete" formnovalidate>حذف قالب</button></form></article>'; }
            if(!$templates)echo '<div class="correspondence-empty-state"><strong>قالب شخصی ندارید</strong><p>در ویرایش نامه، گزینه «ذخیره به‌عنوان قالب شخصی» را بزنید.</p></div>';
            echo '</div>';
        }else{
            $created=query('SELECT d.id,d.subject,d.number,d.status,d.updated_at,d.letter_kind FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id AND m.scope_key=d.sender_scope AND m.user_id=d.created_by WHERE d.sender_scope=? AND d.created_by=? ORDER BY d.updated_at DESC,d.id DESC LIMIT 50',[$scope,$uid])->fetchAll();
            echo '<div class="table-wrap correspondence-table-wrap"><table class="correspondence-table"><thead><tr><th>نوع نامه</th><th>شماره</th><th>موضوع</th><th>وضعیت</th><th>آخرین تغییر</th></tr></thead><tbody>';
            foreach($created as $row){$url='?'.e(http_build_query(['page'=>'correspondence','id'=>(int)$row['id'],'box'=>'drafts']));echo '<tr><td>'.($row['letter_kind']==='internal'?'داخلی':'رسمی صادره').'</td><td>'.e(fa_digits($row['number']??'—')).'</td><td><a href="'.$url.'">'.e($row['subject']).'</a></td><td>'.e($labels[$row['status']]??$row['status']).'</td><td>'.e(jalali_datetime($row['updated_at'])).'</td></tr>';}
            if(!$created)echo '<tr><td colspan="5" class="empty-state">هنوز نامه‌ای ایجاد نکرده‌اید.</td></tr>';
            echo '</tbody></table></div>';
        }
        echo '</section>';return;
    }
    $d=null;if($id){
        try{$d=correspondence_get($id,$scope,$uid);}catch(RuntimeException $ex){echo '<p class="notice">'.e($ex->getMessage()).'</p>';return;}
    }
    if(!$parityReady&&$d&&$d['status']==='draft'&&(int)$d['created_by']===$uid&&$d['sender_scope']===$scope){echo '<section class="card"><h2>ویرایش پیش‌نویس موقتاً در دسترس نیست</h2><p>برای فعال‌شدن ویرایش جدید، مهاجرت ۰۵۴ را اجرا کنید.</p></section>';return;}
    if($view==='new'||($d&&$d['status']==='draft'&&(int)$d['created_by']===$uid&&$d['sender_scope']===$scope)){
        require_permission('automation.create');
        $formPost=$_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='save'?$_POST:[];
        $users=correspondence_user_options($scope);$options=[];$externalCompanies=[];$globalDesk=0;
        if(can('automation.send_external')){$externalCompanies=query("SELECT c.id,c.name,r.desk_user_id FROM companies c JOIN correspondence_registries r ON r.scope_key=CONCAT('c:',c.id) WHERE c.is_active=1 ORDER BY c.name")->fetchAll();$globalDesk=(int)query("SELECT desk_user_id FROM correspondence_registries WHERE scope_key='global'")->fetchColumn();}
        $deskUsers=array_map(static fn($c)=>['id'=>(int)$c['desk_user_id']],$externalCompanies);if($globalDesk)$deskUsers[]=['id'=>$globalDesk];
        $recipientAccess=correspondence_composer_access_map(array_merge($users,$deskUsers));
        if(can('automation.send_internal'))foreach($users as $u){
            $recipientId=(int)$u['id'];$access=$recipientAccess[$recipientId]??null;
            $sameScope=$scope==='global'?($access&&$access['role']==='superadmin'):($access&&(int)($access['company_id']??0)===(int)correspondence_scope_company($scope));
            if($sameScope&&$access['receive'])$options['u:'.$recipientId]=['label'=>$u['full_name'],'confidential'=>$access['confidential']];
        }
        if(can('automation.send_external')){
            foreach($externalCompanies as $c){
                $dest='c:'.$c['id'];$recipientId=(int)$c['desk_user_id'];$access=$recipientAccess[$recipientId]??null;
                if($dest!==$scope&&$access&&(int)($access['company_id']??0)===(int)$c['id']&&$access['receive'])$options['s:'.$dest]=['label'=>'دبیرخانه '.$c['name'],'confidential'=>$access['confidential']];
            }
            $globalAccess=$recipientAccess[$globalDesk]??null;
            if($scope!=='global'&&$globalDesk&&$globalAccess&&$globalAccess['role']==='superadmin'&&$globalAccess['receive'])$options['s:global']=['label'=>'دبیرخانه مدیریت کل','confidential'=>$globalAccess['confidential']];
        }
        $selected=['to'=>[],'cc'=>[]];
        if($formPost){
            foreach(['to','cc'] as $field)if(is_array($formPost[$field]??null))$selected[$field]=array_values(array_filter($formPost[$field],'is_string'));
        }elseif($d)foreach(query('SELECT * FROM correspondence_recipients WHERE correspondence_id=?',[$id])->fetchAll() as $r)$selected[$r['recipient_kind']][]=$r['recipient_scope']===$scope?'u:'.$r['recipient_user_id']:'s:'.$r['recipient_scope'];
        foreach(['to','cc'] as $field)foreach($selected[$field] as $value)if(!isset($options[$value]))$options[$value]=['label'=>'گیرنده ثبت‌شده؛ اکنون در دسترس نیست','confidential'=>false];
        $template=null;$templateId=(int)($_GET['template_id']??0);
        if(!$d&&!$formPost&&$templateId)$template=query('SELECT id,title,description,subject,body,body_html FROM correspondence_templates WHERE id=? AND scope_key=? AND user_id=?',[$templateId,$scope,$uid])->fetch()?:null;
        $letterKind=(string)($formPost['letter_kind']??$d['letter_kind']??$_GET['kind']??'outgoing');if(!in_array($letterKind,['internal','outgoing'],true))$letterKind='outgoing';
        $compositionMode=(string)($formPost['composition_mode']??$d['composition_mode']??$_GET['mode']??'typed');if(!in_array($compositionMode,['typed','scanned'],true))$compositionMode='typed';
        $subject=(string)($formPost['subject']??$d['subject']??$template['subject']??'');$priority=(string)($formPost['priority']??$d['priority']??'normal');$confidentiality=(string)($formPost['confidentiality']??$d['confidentiality']??'normal');
        $editorInitial=is_string($formPost['body_html']??null)?$formPost['body_html']:($template['body_html']??null);
        $editorPlain=is_string($formPost['body']??null)?$formPost['body']:($template['body']??null);
        if(!in_array($priority,['normal','urgent'],true))$priority='normal';
        if(!in_array($confidentiality,['normal','confidential'],true)||($confidentiality==='confidential'&&!can('automation.view_confidential')))$confidentiality='normal';
        $dueValue=(string)($formPost['due_at']??($d&&$d['due_at']?jalali_datetime($d['due_at'],true):''));
        $kindLabel=$letterKind==='internal'?'نامه داخلی بدون شماره دبیرخانه':'نامه رسمی صادره با شماره دبیرخانه';$modeLabel=$compositionMode==='scanned'?'سند اسکن‌شده':'متن تایپ‌شده';
        echo '<section class="card correspondence-compose-card"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">'.($d?'پیش‌نویس':'شروع مکاتبه').'</span><h2>'.($d?'ویرایش پیش‌نویس':'نامه جدید').'</h2><div class="correspondence-compose-context"><span>'.e($kindLabel).'</span><span>'.e($modeLabel).'</span><a href="?page=correspondence&amp;box=new&amp;tab=types">تغییر نوع</a></div></div><p class="muted">گیرنده و سطح محرمانگی را بررسی کنید. ذخیره، نامه را هنوز وارد گردش تأیید نمی‌کند.</p></div><form method="post" class="correspondence-compose-form">'.csrf_field().'<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.($d?$id:0).'"><input type="hidden" name="revision" value="'.(int)($d['revision']??0).'"><input type="hidden" name="related_id" value="'.(int)($d['related_id']??$_GET['reply']??0).'"><input type="hidden" name="letter_kind" value="'.e($letterKind).'"><input type="hidden" name="composition_mode" value="'.e($compositionMode).'">'.($compositionMode==='scanned'?'<p class="notice wide">پس از ذخیره پیش‌نویس، تصویر سند را از بخش «پیوست‌ها» بارگذاری کنید.</p>':'').'<label class="correspondence-subject-field">موضوع نامه<input name="subject" maxlength="250" required value="'.e($subject).'" autocomplete="off"></label>';
        correspondence_rich_editor($d,$editorInitial,is_string($editorPlain)?$editorPlain:null);
        echo '<div class="correspondence-recipient-grid">';
        foreach(['to'=>'گیرندگان اصلی','cc'=>'رونوشت'] as $field=>$caption){
            $selectId='correspondence-'.($field==='to'?'recipients':'copies');$helpId=$selectId.'Help';
            echo '<fieldset class="correspondence-recipient-picker"><legend>'.e($caption).'</legend><label for="'.$selectId.'Search">جست‌وجو در فهرست</label><input id="'.$selectId.'Search" type="search" data-correspondence-recipient-search placeholder="نام کاربر یا دبیرخانه" autocomplete="off"><select id="'.$selectId.'" name="'.$field.'[]" multiple size="6" aria-describedby="'.$helpId.'" data-correspondence-recipient-list>';
            foreach($options as $key=>$option)echo '<option value="'.e($key).'" data-confidential="'.($option['confidential']?'1':'0').'" '.(in_array($key,$selected[$field],true)?'selected':'').'>'.e($option['label']).'</option>';
            echo '</select><small id="'.$helpId.'">چند نفر را هم‌زمان انتخاب کنید. با جست‌وجو، فهرست محدود می‌شود.</small><span class="correspondence-recipient-count" role="status" aria-live="polite"></span></fieldset>';
        }
        echo '</div><div class="correspondence-compose-settings"><label>فوریت<select name="priority"><option value="normal" '.($priority==='normal'?'selected':'').'>عادی</option><option value="urgent" '.($priority==='urgent'?'selected':'').'>فوری</option></select></label><label>محرمانگی<select name="confidentiality" data-correspondence-confidentiality><option value="normal" '.($confidentiality==='normal'?'selected':'').'>عادی</option>';
        if(can('automation.view_confidential'))echo '<option value="confidential" '.($confidentiality==='confidential'?'selected':'').'>محرمانه</option>';
        echo '</select><small>نامه محرمانه فقط به کاربران دارای مجوز قابل ارسال است.</small></label><label>مهلت پاسخ (شمسی)<input name="due_at" inputmode="numeric" placeholder="۱۴۰۵/۰۹/۳۰" value="'.e($dueValue).'" autocomplete="off"></label></div><details class="correspondence-save-template"><summary>ذخیره محتوای این نامه به‌عنوان قالب شخصی</summary><div class="form-grid"><label>عنوان قالب<input name="template_title" maxlength="120" value="'.e($template['title']??$subject).'"></label><label>شرح کوتاه<input name="template_description" maxlength="500" value="'.e($template['description']??'').'"></label></div></details><div class="correspondence-form-actions"><button name="action" value="save">ذخیره پیش‌نویس</button><button class="secondary" name="action" value="template_save">ذخیره به‌عنوان قالب شخصی</button><a class="button-link secondary" href="?page=correspondence">بازگشت به کارتابل</a></div></form></section>';
        if($d)correspondence_attachment_panel($d,$scope,$uid);
        if($d){echo '<section class="card"><h2>گردش تأیید</h2><p>تأییدکنندگان انتخابی به ترتیب فهرست اقدام می‌کنند. بدون انتخاب، نامه برای صدور آماده می‌شود.</p><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'">';correspondence_select_users(array_filter($users,fn($u)=>(int)$u['id']!==$uid),'approvers');echo '<label>مسئول صدور';correspondence_select_users(array_filter($users,fn($u)=>correspondence_user_allowed($scope,(int)$u['id'],'automation.sign',$d['confidentiality']==='confidential')),'issuer_id',false,[$uid]);echo '</label><button name="action" value="submit">ارسال به گردش تأیید</button></form></section>';}
        return;
    }
    if($d){
        query('UPDATE correspondence_mailbox SET read_at=COALESCE(read_at,NOW()) WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
        query('UPDATE correspondence_notifications SET read_at=COALESCE(read_at,NOW()) WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
        $kindLabel=$d['letter_kind']==='internal'?'نامه داخلی':'نامه رسمی صادره';$modeLabel=$d['composition_mode']==='scanned'?'اسکن‌شده':'تایپ‌شده';$numberLabel=$d['number']?fa_digits($d['number']):($d['letter_kind']==='internal'?'بدون شماره دبیرخانه':'پیش‌نویس');
        echo '<div class="correspondence-detail"><a class="correspondence-back" href="?page=correspondence&amp;box='.e($view).'">بازگشت به '.e(['sent'=>'نامه‌های صادره','drafts'=>'پیش‌نویس‌ها','unread'=>'خوانده‌نشده','pending'=>'در انتظار تأیید','actions'=>'در انتظار اقدام','search'=>'جست‌وجو'][$view]??'کارتابل').'</a><article class="card correspondence-document"><div class="correspondence-document__header"><div><span class="correspondence-status correspondence-status--'.e($d['status']). '">'.e($labels[$d['status']]??$d['status']).'</span><h2>'.e($d['subject']).'</h2><div class="correspondence-document__meta"><span>'.e($kindLabel).' · '.e($modeLabel).'</span><span>شماره: '.e($numberLabel).'</span><span>تاریخ: '.e(jalali_datetime($d['issued_at']??$d['created_at'])).'</span><span>مهلت: '.e($d['due_at']?jalali_datetime($d['due_at']):'بدون مهلت').'</span></div></div></div><div class="letter-content">'.correspondence_rich_html($d).'</div>';
        if($d['related_id'])echo '<a href="?page=correspondence&id='.(int)$d['related_id'].'">نامه مرتبط</a>';
        if($d['status']==='issued')echo '<div class="correspondence-document__actions"><a class="button-link secondary" href="?page=correspondence&amp;id='.$id.'&amp;export=pdf">دریافت PDF</a><a class="button-link secondary" href="?page=correspondence&amp;id='.$id.'&amp;export=docx">دریافت Word</a><a class="button-link secondary" href="?page=correspondence&amp;id='.$id.'&amp;export=print" target="_blank" rel="noopener">چاپ نامه</a></div>';
        if(in_array($d['status'],['issued','voided'],true)&&$d['number']){$v=correspondence_verification($d);echo '<p class="correspondence-verification">شناسه اصالت: <code dir="ltr">'.e($v['code']).'</code> — <a href="?'.e(http_build_query(['page'=>'correspondence','box'=>'verify','number'=>$v['number'],'verification_code'=>$v['code']])).'">استعلام</a></p>';}
        echo '</article>';correspondence_read_receipts($d,$scope,$uid);correspondence_archive_panel($d,$scope,$uid);correspondence_attachment_panel($d,$scope,$uid);echo '<section class="card correspondence-actions"><h2>اقدامات و پیگیری</h2>';
        if(in_array($d['status'],['pending','approved'],true)&&$d['sender_scope']===$scope&&(int)$d['created_by']===$uid&&can('automation.create'))correspondence_button($id,'withdraw','بازگشت به پیش‌نویس');
        if($d['status']==='issued'&&$d['sender_scope']===$scope&&can('automation.manage_registry'))echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>علت ابطال<input name="reason" required maxlength="1000"></label><button name="action" value="void">ابطال رسمی</button></form>';
        if($d['status']==='pending'&&can('automation.approve')){
            echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>علت رد (در صورت رد)<input name="reason" maxlength="1000"></label><button name="action" value="approve">تأیید</button> <button name="action" value="reject">بازگشت جهت اصلاح</button></form>';
        }
        if($d['status']==='approved'&&$d['sender_scope']===$scope&&can('automation.sign')&&(int)query('SELECT user_id FROM correspondence_issuers WHERE correspondence_id=? AND revision=?',[$id,$d['revision']])->fetchColumn()===$uid){echo '<p>صدور با تأیید داخلی کاربر؛ امضای دیجیتال رمزنگاری‌شده نیست.</p>';correspondence_button($id,'issue','تأیید داخلی و صدور');}
        if($d['status']==='issued'&&can('automation.create'))echo '<a class="button-link secondary" href="?page=correspondence&amp;box=new&amp;reply='.$id.'">پاسخ رسمی</a>';
        foreach(['archive'=>'بایگانی شخصی','trash'=>'حذف از کارتابل','restore'=>'بازیابی','star'=>'تغییر ستاره'] as $action=>$label)if(can(match($action){'archive'=>'automation.archive','trash'=>'automation.delete','restore'=>'automation.restore',default=>'automation.view'}))correspondence_button($id,$action,$label);
        if($d['access_kind']!=='sender')correspondence_button($id,'mark_unread','علامت‌گذاری به‌عنوان خوانده‌نشده');
        if($d['status']==='issued'&&can('automation.refer')){
            echo '<h3>ارجاع درون سازمانی</h3><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'">';correspondence_select_users(array_filter(correspondence_user_options($scope),fn($u)=>(int)$u['id']!==$uid),'targets');echo '<label>دستور اقدام<input name="instruction" maxlength="1000" required></label><label>مهلت (شمسی)<input name="due_at" placeholder="۱۴۰۵/۰۹/۳۰"></label><button name="action" value="refer">ارجاع</button></form>';
        }
        foreach(query('SELECT * FROM correspondence_referrals WHERE correspondence_id=? AND scope_key=? AND (from_user=? OR to_user=?) ORDER BY id DESC',[$id,$scope,$uid,$uid])->fetchAll() as $r){
            echo '<p>'.e($r['instruction']).' — '.($r['completed_at']?'انجام‌شده':'در انتظار اقدام').'</p>';
            if(!$r['completed_at']&&(int)$r['to_user']===$uid)echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="referral_id" value="'.(int)$r['id'].'"><label>نتیجه اقدام<input name="result_text" required maxlength="1000"></label><button name="action" value="complete">اتمام اقدام</button></form>';
        }
        echo '<h3>یادداشت</h3><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><textarea name="note" required maxlength="2000"></textarea><label><input type="checkbox" name="personal" value="1"> فقط برای من</label><button name="action" value="note">ثبت یادداشت</button></form></section><section class="card correspondence-history"><h2>گردش نامه</h2>';
        $events=query("SELECT event_type,detail,created_at FROM correspondence_events WHERE correspondence_id=? AND (visibility='shared' OR (scope_key=? AND (visibility='internal' OR (visibility='personal' AND actor_id=?)))) ORDER BY id DESC LIMIT 200",[$id,$scope,$uid])->fetchAll();
        $types=['saved'=>'ذخیره','submitted'=>'ارسال برای تأیید','approve'=>'تأیید','reject'=>'بازگشت','issued'=>'صدور','referred'=>'ارجاع','completed'=>'اتمام اقدام','note'=>'یادداشت','archive'=>'بایگانی','trash'=>'حذف شخصی','restore'=>'بازیابی','star'=>'ستاره','mark_unread'=>'علامت‌گذاری خوانده‌نشده','withdrawn'=>'بازگشت به پیش‌نویس','voided'=>'ابطال رسمی','void_reason'=>'علت ابطال','archive_organization'=>'بایگانی سازمانی','unarchive_organization'=>'خروج از بایگانی سازمانی'];
        foreach($events as $event)echo '<p>'.e(jalali_datetime($event['created_at'])).' — '.e($types[$event['event_type']]??$event['event_type']).' '.e($event['detail']??'').'</p>';
        echo '</section></div>';return;
    }
    $condition=match($view){'sent'=>"m.access_kind='sender' AND d.status='issued'",'drafts'=>"m.access_kind='sender' AND d.status='draft'",'urgent'=>"d.priority='urgent'",'actions'=>"EXISTS(SELECT 1 FROM correspondence_referrals r WHERE r.correspondence_id=d.id AND r.scope_key=m.scope_key AND r.to_user=m.user_id AND r.completed_at IS NULL)",'followup'=>"EXISTS(SELECT 1 FROM correspondence_referrals r WHERE r.correspondence_id=d.id AND r.scope_key=m.scope_key AND (r.from_user=m.user_id OR r.to_user=m.user_id))",'overdue'=>"EXISTS(SELECT 1 FROM correspondence_referrals r WHERE r.correspondence_id=d.id AND r.scope_key=m.scope_key AND r.to_user=m.user_id AND r.completed_at IS NULL AND r.due_at<CURDATE())",'unread'=>"m.read_at IS NULL AND m.access_kind<>'sender'",'pending'=>"d.status IN ('pending','approved')",'starred'=>'m.starred=1','archive'=>'m.archived_at IS NOT NULL','trash'=>'m.deleted_at IS NOT NULL','search'=>'1=1',default=>"m.access_kind<>'sender'"};
    if($view!=='trash')$condition.=' AND m.deleted_at IS NULL';
    if(!in_array($view,['archive','trash'],true))$condition.=' AND m.archived_at IS NULL';
    try{$filters=correspondence_filter_values($_GET);}catch(RuntimeException $e){echo '<p class="notice">'.e($e->getMessage()).'</p>';$filters=correspondence_filter_values([]);}
    $args=[$scope,$uid,can('automation.view_confidential')?1:0];
    if($filters['q']!==''){$condition.=" AND (d.subject LIKE ? ESCAPE '!' OR d.number LIKE ? ESCAPE '!' OR d.body LIKE ? ESCAPE '!')";$q='%'.str_replace(['!','%','_'],['!!','!%','!_'],registry_import_digits($filters['q'])).'%';array_push($args,$q,$q,$q);}
    if($filters['record_id']!==''){$condition.=' AND d.id=?';$args[]=(int)$filters['record_id'];}
    if($filters['sender_id']!==''){$condition.=' AND d.created_by=?';$args[]=(int)$filters['sender_id'];}
    if($filters['recipient_id']!==''){$condition.=' AND EXISTS(SELECT 1 FROM correspondence_recipients rr WHERE rr.correspondence_id=d.id AND rr.recipient_scope=m.scope_key AND rr.recipient_user_id=?)';$args[]=(int)$filters['recipient_id'];}
    if($filters['official_number']!==''){$condition.=" AND d.number LIKE ? ESCAPE '!'";$args[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],registry_import_digits($filters['official_number'])).'%';}
    foreach(['subject'=>'d.subject','text'=>'d.body'] as $field=>$column)if($filters[$field]!==''){$condition.=" AND ".$column." LIKE ? ESCAPE '!'";$args[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$filters[$field]).'%';}
    foreach(['status','priority','confidentiality'] as $field)if($filters[$field]!==''){$condition.=' AND d.'.$field.'=?';$args[]=$filters[$field];}
    if($filters['direction']!=='')$condition.=$filters['direction']==='external'?" AND EXISTS(SELECT 1 FROM correspondence_recipients r WHERE r.correspondence_id=d.id AND r.recipient_scope<>d.sender_scope)":" AND NOT EXISTS(SELECT 1 FROM correspondence_recipients r WHERE r.correspondence_id=d.id AND r.recipient_scope<>d.sender_scope)";
    if($filters['read_state']!=='')$condition.=$filters['read_state']==='unread'?" AND m.access_kind<>'sender' AND m.read_at IS NULL":" AND m.access_kind<>'sender' AND m.read_at IS NOT NULL";
    if($filters['attachment_state']!=='')$condition.=$filters['attachment_state']==='has'?' AND EXISTS(SELECT 1 FROM correspondence_attachments a WHERE a.correspondence_id=d.id)':' AND NOT EXISTS(SELECT 1 FROM correspondence_attachments a WHERE a.correspondence_id=d.id)';
    if($filters['date_from']!==''){$condition.=' AND d.created_at>=?';$args[]=$filters['date_from'].' 00:00:00';}
    if($filters['date_to']!==''){$condition.=' AND d.created_at<DATE_ADD(?,INTERVAL 1 DAY)';$args[]=$filters['date_to'];}
    $searchHistory=[];
    if($view==='search'){$searchValues=array_filter($filters,static fn($value,$key)=>$key!=='page_no'&&$value!=='',ARRAY_FILTER_USE_BOTH);$searchKey=hash('sha256',json_encode($searchValues,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));if(!is_array($_SESSION['correspondence_search_history']??null))$_SESSION['correspondence_search_history']=[];$searchHistory=$_SESSION['correspondence_search_history'][$scope]??[];if(!is_array($searchHistory))$searchHistory=[];if($searchValues&&(!isset($searchHistory[0]['key'])||$searchHistory[0]['key']!==$searchKey)){array_unshift($searchHistory,['key'=>$searchKey,'filters'=>$searchValues]);$searchHistory=array_slice($searchHistory,0,8);$_SESSION['correspondence_search_history'][$scope]=$searchHistory;}}
    $viewTitles=['inbox'=>'کارتابل','sent'=>'نامه‌های صادره','drafts'=>'پیش‌نویس‌ها','unread'=>'خوانده‌نشده','pending'=>'در انتظار تأیید','actions'=>'در دست اقدام','followup'=>'پیگیری مکاتبات','overdue'=>'اقدامات معوق','urgent'=>'نامه‌های فوری','starred'=>'ستاره‌دار','archive'=>'بایگانی شخصی','trash'=>'سطل زباله','search'=>'جست‌وجوی پیشرفته'];
    echo '<section class="card correspondence-list-panel"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">مدیریت نامه‌ها</span><h2>'.e($viewTitles[$view]??'کارتابل').'</h2></div><p class="muted">موضوع، شماره، متن نامه و مهلت اقدام را از یک فهرست پیگیری کنید.</p></div><form method="get" class="correspondence-filters"><input type="hidden" name="page" value="correspondence"><input type="hidden" name="box" value="'.e($view).'"><div class="correspondence-filter-search"><label for="correspondenceSearch">جست‌وجو در نامه‌ها</label><div><input id="correspondenceSearch" type="search" name="q" value="'.e($filters['q']).'" placeholder="موضوع، شماره رسمی یا متن نامه" autocomplete="off"><button>جست‌وجو</button></div></div><details class="correspondence-advanced-filters" '.($view==='search'?'open':'').'><summary>فیلترهای پیشرفته</summary><div class="form-grid"><label>شناسه داخلی<input name="record_id" inputmode="numeric" value="'.e($filters['record_id']).'"></label><label>شماره دبیرخانه<input name="official_number" value="'.e($filters['official_number']).'"></label><label>موضوع نامه<input name="subject" value="'.e($filters['subject']).'"></label><label>متن نامه<input name="text" value="'.e($filters['text']).'"></label>';
    if($view==='search'){$searchUsers=correspondence_user_options($scope);foreach(['sender_id'=>'فرستنده','recipient_id'=>'گیرنده داخلی'] as $field=>$caption){echo '<label>'.e($caption).'<select name="'.$field.'"><option value="">همه</option>';foreach($searchUsers as $searchUser)echo '<option value="'.(int)$searchUser['id'].'" '.((string)$filters[$field]===(string)$searchUser['id']?'selected':'').'>'.e($searchUser['full_name']).'</option>';echo '</select></label>';}}
    foreach(['status'=>['وضعیت',$labels],'priority'=>['فوریت',['normal'=>'عادی','urgent'=>'فوری']],'confidentiality'=>['محرمانگی',['normal'=>'عادی','confidential'=>'محرمانه']],'direction'=>['نوع مکاتبه',['internal'=>'داخلی','external'=>'بین‌شرکتی']],'read_state'=>['وضعیت خواندن',['unread'=>'خوانده‌نشده','read'=>'خوانده‌شده']],'attachment_state'=>['پیوست',['has'=>'دارای پیوست','none'=>'بدون پیوست']]] as $key=>[$label,$opts]){
        echo '<label>'.e($label).'<select name="'.$key.'"><option value="">همه</option>';foreach($opts as $val=>$name)echo '<option value="'.e($val).'" '.($filters[$key]===$val?'selected':'').'>'.e($name).'</option>';echo '</select></label>';
    }
    foreach(['date_from'=>'از تاریخ ایجاد','date_to'=>'تا تاریخ ایجاد'] as $key=>$label)echo '<label>'.e($label).'<input name="'.$key.'" placeholder="۱۴۰۵/۰۹/۲۵" value="'.e($filters[$key]===''?'':jalali_datetime($filters[$key],true)).'"></label>';
    echo '</div><div class="correspondence-filter-actions"><button>اعمال فیلترها</button><a href="?page=correspondence&amp;box='.e($view).'">پاک‌کردن فیلترها</a></div></details></form>';
    if($view==='search'&&$searchHistory){echo '<details class="correspondence-search-history"><summary>جست‌وجوهای اخیر</summary><div>';foreach($searchHistory as $index=>$entry){$params=array_merge(['page'=>'correspondence','box'=>'search'],$entry['filters']);unset($params['page_no']);$caption=(string)($entry['filters']['q']??$entry['filters']['subject']??$entry['filters']['official_number']??('جست‌وجوی '.fa_digits($index+1)));echo '<a href="?'.e(http_build_query($params)).'">'.e($caption).'</a>'; }echo '</div></details>';}
    $from=' FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id LEFT JOIN users u ON u.id=d.created_by WHERE '.correspondence_access_sql().' AND '.$condition;
    $total=(int)query('SELECT COUNT(*)'.$from,$args)->fetchColumn();$size=50;$pages=max(1,(int)ceil($total/$size));$page=min($pages,$filters['page_no']);$offset=($page-1)*$size;
    echo '<div class="correspondence-list-meta"><span>نتیجه: <strong>'.e(fa_digits($total)).'</strong> نامه</span><span>صفحه '.e(fa_digits($page)).' از '.e(fa_digits($pages)).'</span></div><div class="table-wrap correspondence-table-wrap" tabindex="0" role="region" aria-label="فهرست نامه‌ها؛ برای دیدن ستون‌های بیشتر پیمایش افقی کنید"><table class="correspondence-table"><thead><tr><th>نوع</th><th>شماره</th><th>موضوع و فرستنده</th><th>وضعیت</th><th>به‌روزرسانی و مهلت</th></tr></thead><tbody>';
    $typeColumns=$parityReady?'d.letter_kind,d.composition_mode':'\'outgoing\' letter_kind,\'typed\' composition_mode';
    $rows=query("SELECT d.id,d.number,d.subject,d.status,d.updated_at,d.due_at,d.priority,d.confidentiality,".$typeColumns.",d.sender_scope,d.created_by,m.read_at,m.starred,m.access_kind,COALESCE(u.full_name,'کاربر غیرفعال') sender_name,(SELECT COUNT(*) FROM correspondence_attachments a WHERE a.correspondence_id=d.id) attachment_count".$from.' ORDER BY d.updated_at DESC,d.id DESC LIMIT '.$size.' OFFSET '.$offset,$args)->fetchAll();
    foreach($rows as $r){
        $type=match($r['access_kind']){'sender'=>'ارسالی','approver'=>'جهت تأیید','referral'=>'ارجاع',default=>'دریافتی'};
        $sender=$r['sender_scope']===$scope?'ارسال‌شده از سوی شما':'فرستنده: '.$r['sender_name'];
        $subjectUrl='?'.e(http_build_query(['page'=>'correspondence','id'=>(int)$r['id'],'box'=>$view]));$letterType=$r['letter_kind']==='internal'?'داخلی':'رسمی';$formatType=$r['composition_mode']==='scanned'?'اسکن':'تایپی';$numberLabel=$r['number']?fa_digits($r['number']):($r['letter_kind']==='internal'?'بدون شماره':'پیش‌نویس');
        echo '<tr'.(!$r['read_at']&&$r['access_kind']!=='sender'?' class="is-unread"':'').'><td><span class="correspondence-kind correspondence-kind--'.e($r['access_kind']).'">'.e($type).'</span><small class="correspondence-row-meta">'.e($letterType).' · '.e($formatType).'</small></td><td class="correspondence-number">'.e($numberLabel).'</td><td><a class="correspondence-subject" href="'.$subjectUrl.'">'.e(($r['starred']?'★ ':'').$r['subject']).'</a><small class="correspondence-row-meta">'.e($sender).($r['attachment_count']?' · '.fa_digits((int)$r['attachment_count']).' پیوست':'').'</small></td><td><span class="correspondence-status correspondence-status--'.e($r['status']).'">'.e($labels[$r['status']]??$r['status']).'</span>'.($r['priority']==='urgent'?'<span class="correspondence-priority">فوری</span>':'').($r['confidentiality']==='confidential'?'<span class="correspondence-confidential">محرمانه</span>':'').(!$r['read_at']&&$r['access_kind']!=='sender'?'<small class="correspondence-unread-mark">خوانده‌نشده</small>':'').'</td><td><span>'.e(jalali_datetime($r['updated_at'])).'</span><small class="correspondence-row-meta">مهلت: '.e($r['due_at']?jalali_datetime($r['due_at']):'بدون مهلت').'</small></td></tr>';
    }
    if(!$rows)echo '<tr><td colspan="5"><div class="correspondence-empty-state"><span aria-hidden="true">⌕</span><strong>نامه‌ای در این پوشه پیدا نشد</strong><p>فیلترها را تغییر دهید یا دوباره جست‌وجو کنید.</p></div></td></tr>';
    echo '</tbody></table></div><div class="correspondence-pagination"><span>نتیجه '.e(fa_digits($total)).' — صفحه '.e(fa_digits($page)).' از '.e(fa_digits($pages)).'</span>';
    foreach([$page-1=>'قبلی',$page+1=>'بعدی'] as $n=>$label)if($n>=1&&$n<=$pages)echo '<a href="?'.e(http_build_query(array_merge($filters,['page'=>'correspondence','box'=>$view,'page_no'=>$n]))).'">'.e($label).'</a>';
    echo '</div></section>';
}


function correspondence_archive_manage(string $scope,int $uid,string $action,array $input):void {
    require_permission('automation.manage_archive');$pdo=db();$pdo->beginTransaction();
    try{
        if($action==='archive_folder'){
            $name=correspondence_text($input['folder_name']??null,150);
            query('INSERT INTO correspondence_archive_folders(scope_key,name,created_by) VALUES(?,?,?)',[$scope,$name,$uid]);
            audit('correspondence.archive.folder','Folder created',correspondence_scope_company($scope));
        }else{
            $id=(int)($input['id']??0);$d=correspondence_get($id,$scope,$uid,true);
            if(!in_array($d['status'],['issued','voided'],true))throw new RuntimeException('فقط نامه رسمی قابل بایگانی سازمانی است.');
            if($action==='archive_organization'){
                $folder=(int)($input['folder_id']??0);
                if(!query('SELECT 1 FROM correspondence_archive_folders WHERE id=? AND scope_key=?',[$folder,$scope])->fetchColumn())throw new RuntimeException('پوشه متعلق به سازمان شما نیست.');
                query('INSERT INTO correspondence_archive_entries(scope_key,correspondence_id,folder_id,archived_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE folder_id=VALUES(folder_id),archived_by=VALUES(archived_by),archived_at=NOW()',[$scope,$id,$folder,$uid]);
            }elseif($action==='unarchive_organization'){
                if(!query('DELETE FROM correspondence_archive_entries WHERE scope_key=? AND correspondence_id=?',[$scope,$id])->rowCount())throw new RuntimeException('نامه در بایگانی سازمان نیست.');
            }else throw new RuntimeException('عملیات بایگانی نامعتبر است.');
            correspondence_event($id,$scope,$uid,$action,'internal');
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_archive_panel(array $d,string $scope,int $uid):void {
    if(!in_array($d['status'],['issued','voided'],true)||!can('automation.manage_archive'))return;
    $folders=query('SELECT id,name FROM correspondence_archive_folders WHERE scope_key=? ORDER BY name LIMIT 500',[$scope])->fetchAll();
    $current=(int)query('SELECT folder_id FROM correspondence_archive_entries WHERE scope_key=? AND correspondence_id=?',[$scope,$d['id']])->fetchColumn();
    echo '<section class="card"><h2>بایگانی سازمانی</h2><p>طبقه‌بندی مشترک سازمان؛ مجوز مشاهده نامه تغییری نمی‌کند.</p>';
    if(!$folders)echo '<p><a href="?page=correspondence&box=organization_archive">تعریف پوشه بایگانی</a></p>';
    else{
        echo '<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="id" value="'.(int)$d['id'].'"><label>پوشه<select name="folder_id" required><option value="">انتخاب کنید</option>';
        foreach($folders as $folder)echo '<option value="'.(int)$folder['id'].'" '.((int)$folder['id']===$current?'selected':'').'>'.e($folder['name']).'</option>';
        echo '</select></label><button name="action" value="archive_organization">ثبت طبقه‌بندی</button></form>';
        if($current)correspondence_button((int)$d['id'],'unarchive_organization','خروج از بایگانی سازمانی');
    }
    echo '</section>';
}
function correspondence_archive_render(string $scope,int $uid):void {
    require_permission('automation.view');
    $folders=query('SELECT id,name FROM correspondence_archive_folders WHERE scope_key=? ORDER BY name LIMIT 500',[$scope])->fetchAll();
    echo '<section class="card"><h2>بایگانی سازمانی</h2><p>فقط نامه‌هایی نمایش داده می‌شوند که به کارتابل شما دسترسی داده شده است.</p>';
    if(can('automation.manage_archive'))echo '<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="archive_folder"><label>نام پوشه جدید<input name="folder_name" required maxlength="150"></label><button>افزودن پوشه</button></form>';
    echo '<form method="get" class="form-grid"><input type="hidden" name="page" value="correspondence"><input type="hidden" name="box" value="organization_archive"><label>پوشه<select name="folder_id"><option value="">همه پوشه‌ها</option>';
    $folderId=(int)($_GET['folder_id']??0);
    foreach($folders as $folder)echo '<option value="'.(int)$folder['id'].'" '.((int)$folder['id']===$folderId?'selected':'').'>'.e($folder['name']).'</option>';
    echo '</select></label><button>نمایش</button></form><div class="table-wrap"><table><thead><tr><th>پوشه</th><th>شماره</th><th>موضوع</th><th>تاریخ بایگانی</th></tr></thead><tbody>';
    $args=[$scope,$uid,can('automation.view_confidential')?1:0];$filter='';
    if($folderId){$filter=' AND a.folder_id=?';$args[]=$folderId;}
    $rows=query('SELECT d.id,d.number,d.subject,a.archived_at,f.name FROM correspondence_archive_entries a JOIN correspondence_archive_folders f ON f.id=a.folder_id AND f.scope_key=a.scope_key JOIN correspondences d ON d.id=a.correspondence_id JOIN correspondence_mailbox m ON m.correspondence_id=d.id AND m.scope_key=a.scope_key WHERE '.correspondence_access_sql().$filter.' ORDER BY a.archived_at DESC,d.id DESC LIMIT 200',$args)->fetchAll();
    foreach($rows as $r)echo '<tr><td>'.e($r['name']).'</td><td>'.e(fa_digits($r['number']??'—')).'</td><td><a href="?page=correspondence&id='.(int)$r['id'].'">'.e($r['subject']).'</a></td><td>'.e(jalali_datetime($r['archived_at'])).'</td></tr>';
    if(!$rows)echo '<tr><td colspan="4">نامه‌ای یافت نشد.</td></tr>';
    echo '</tbody></table></div></section>';
}

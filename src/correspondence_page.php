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
function correspondence_button(int $id,string $action,string $label):void {
    echo '<form method="post" class="inline-form">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><button name="action" value="'.e($action).'">'.e($label).'</button></form>';
}
function render_correspondence():void {
    require_permission('automation.view');
    if(!correspondence_ready()){echo '<section class="card sy-module-heading"><div><h1>اتوماسیون اداری</h1><p class="muted">مدیریت نامه‌ها و گردش مکاتبات</p></div></section><p class="notice" role="alert">برای فعال شدن اتوماسیون، مهاجرت ۰۴۱ باید اجرا شود.</p>';return;}
    [$scope,$uid]=correspondence_context();$id=(int)($_GET['id']??0);$view=(string)($_GET['box']??'inbox');
    $labels=['draft'=>'پیش‌نویس','pending'=>'در انتظار تأیید','approved'=>'آماده صدور','issued'=>'صادرشده','voided'=>'باطل'];
    echo '<section class="card sy-module-heading"><div><h1>اتوماسیون اداری</h1><p class="muted">نامه‌ها، ارجاع‌ها و پیگیری اقدامات در کارتابل سازمانی</p></div>';
    if(can('automation.create'))echo '<a class="button-link" href="?page=correspondence&amp;box=new">نامه جدید</a>';
    echo '</section>';
    $navGroups=['کارتابل'=>[
        'inbox'=>['کارتابل','?page=correspondence'],'sent'=>['صادره','?page=correspondence&amp;box=sent'],'unread'=>['خوانده‌نشده','?page=correspondence&amp;box=unread'],'pending'=>['در انتظار تأیید','?page=correspondence&amp;box=pending'],'drafts'=>['پیش‌نویس‌ها','?page=correspondence&amp;box=drafts'],'actions'=>['در انتظار اقدام','?page=correspondence&amp;box=actions'],'overdue'=>['معوق','?page=correspondence&amp;box=overdue'],'urgent'=>['فوری','?page=correspondence&amp;box=urgent'],'starred'=>['ستاره‌دار','?page=correspondence&amp;box=starred']],
        'بایگانی و پیگیری'=>['archive'=>['بایگانی','?page=correspondence&amp;box=archive'],'organization_archive'=>['بایگانی سازمانی','?page=correspondence&amp;box=organization_archive'],'trash'=>['سطل زباله','?page=correspondence&amp;box=trash'],'notifications'=>['اعلان‌ها','?page=correspondence&amp;box=notifications']],
        'گزارش و تنظیمات'=>['dashboard'=>['داشبورد','?page=correspondence&amp;box=dashboard'],'verify'=>['استعلام اصالت','?page=correspondence&amp;box=verify']]];
    if(can('automation.manage_registry'))$navGroups['گزارش و تنظیمات']['registry']=['تنظیمات دبیرخانه','?page=correspondence&amp;box=registry'];
    if(can('automation.manage_organization'))$navGroups['گزارش و تنظیمات']['organization']=['ساختار سازمانی','?page=correspondence&amp;box=organization'];
    echo '<nav class="card correspondence-nav" aria-label="بخش‌های اتوماسیون">';
    foreach($navGroups as $group=>$links){echo '<div class="correspondence-nav__group"><span class="correspondence-nav__label">'.e($group).'</span><div class="correspondence-nav__links">';foreach($links as $key=>[$label,$href])echo '<a class="correspondence-nav__link" href="'.$href.'"'.($view===$key?' aria-current="page"':'').'>'.e($label).'</a>';echo '</div></div>';}
    echo '</nav>';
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
    if($view==='dashboard'){correspondence_render_summary($scope,$uid);return;}
    if($view==='registry'){
        require_permission('automation.manage_registry');$users=correspondence_user_options($scope);$r=query('SELECT * FROM correspondence_registries WHERE scope_key=?',[$scope])->fetch();
        echo '<section class="card"><h2>دبیرخانه</h2><form method="post">'.csrf_field().'<input type="hidden" name="action" value="registry"><label>مسئول دریافت نامه بین‌شرکتی';
        correspondence_select_users($users,'desk_user_id',false,$r?[(int)$r['desk_user_id']]:[]);
        echo '</label><label>پیشوند لاتین شماره نامه<input name="prefix" maxlength="24" required value="'.e($r['prefix']??'').'"></label><button>ذخیره</button></form></section>';return;
    }
    $d=null;if($id){
        try{$d=correspondence_get($id,$scope,$uid);}catch(RuntimeException $ex){echo '<p class="notice">'.e($ex->getMessage()).'</p>';return;}
    }
    if($view==='new'||($d&&$d['status']==='draft'&&(int)$d['created_by']===$uid&&$d['sender_scope']===$scope)){
        require_permission('automation.create');
        $users=correspondence_user_options($scope);$options=[];
        if(can('automation.send_internal'))foreach($users as $u)$options['u:'.$u['id']]=$u['full_name'];
        if(can('automation.send_external')){
            foreach(query("SELECT c.id,c.name FROM companies c JOIN correspondence_registries r ON r.scope_key=CONCAT('c:',c.id) WHERE c.is_active=1 ORDER BY c.name")->fetchAll() as $c)if('c:'.$c['id']!==$scope)$options['s:c:'.$c['id']]='دبیرخانه '.$c['name'];
            if($scope!=='global'&&query("SELECT 1 FROM correspondence_registries WHERE scope_key='global'")->fetchColumn())$options['s:global']='دبیرخانه مدیریت کل';
        }
        $selected=['to'=>[],'cc'=>[]];
        if($d)foreach(query('SELECT * FROM correspondence_recipients WHERE correspondence_id=?',[$id])->fetchAll() as $r)$selected[$r['recipient_kind']][]=$r['recipient_scope']===$scope?'u:'.$r['recipient_user_id']:'s:'.$r['recipient_scope'];
        echo '<section class="card"><h2>'.($d?'ویرایش پیش‌نویس':'نامه جدید').'</h2><form method="post">'.csrf_field().'<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.($d?$id:0).'"><input type="hidden" name="revision" value="'.(int)($d['revision']??0).'"><input type="hidden" name="related_id" value="'.(int)($d['related_id']??$_GET['reply']??0).'"><label>موضوع<input name="subject" maxlength="250" required value="'.e($d['subject']??'').'"></label>';correspondence_rich_editor($d);
        foreach(['to'=>'گیرندگان اصلی','cc'=>'رونوشت'] as $field=>$caption){
            echo '<label>'.$caption.'<select multiple size="5" name="'.$field.'[]">';
            foreach($options as $key=>$label)echo '<option value="'.e($key).'" '.(in_array($key,$selected[$field],true)?'selected':'').'>'.e($label).'</option>';
            echo '</select></label>';
        }
        echo '<label>فوریت<select name="priority"><option value="normal">عادی</option><option value="urgent" '.(($d['priority']??'')==='urgent'?'selected':'').'>فوری</option></select></label><label>محرمانگی<select name="confidentiality"><option value="normal">عادی</option>';
        if(can('automation.view_confidential'))echo '<option value="confidential" '.(($d['confidentiality']??'')==='confidential'?'selected':'').'>محرمانه</option>';
        echo '</select></label><label>مهلت پاسخ (شمسی)<input name="due_at" placeholder="۱۴۰۵/۰۹/۳۰" value="'.e($d&&$d['due_at']?jalali_datetime($d['due_at'],true):'').'"></label><button>ذخیره پیش‌نویس</button></form></section>';
        if($d)correspondence_attachment_panel($d,$scope,$uid);
        if($d){echo '<section class="card"><h2>گردش تأیید</h2><p>تأییدکنندگان انتخابی به ترتیب فهرست اقدام می‌کنند. بدون انتخاب، نامه برای صدور آماده می‌شود.</p><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'">';correspondence_select_users(array_filter($users,fn($u)=>(int)$u['id']!==$uid),'approvers');echo '<label>مسئول صدور';correspondence_select_users(array_filter($users,fn($u)=>correspondence_user_allowed($scope,(int)$u['id'],'automation.sign',$d['confidentiality']==='confidential')),'issuer_id',false,[$uid]);echo '</label><button name="action" value="submit">ارسال به گردش تأیید</button></form></section>';}
        return;
    }
    if($d){
        query('UPDATE correspondence_mailbox SET read_at=COALESCE(read_at,NOW()) WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
        query('UPDATE correspondence_notifications SET read_at=COALESCE(read_at,NOW()) WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
        echo '<article class="card"><h2>'.e($d['subject']).'</h2><p>'.e($labels[$d['status']]??$d['status']).' | شماره: '.e(fa_digits($d['number']??'—')).' | تاریخ: '.e(jalali_datetime($d['issued_at']??$d['created_at'])).'</p><p>مهلت: '.e($d['due_at']?jalali_datetime($d['due_at']):'—').'</p><div class="letter-content">'.correspondence_rich_html($d).'</div>';
        if($d['related_id'])echo '<a href="?page=correspondence&id='.(int)$d['related_id'].'">نامه مرتبط</a>';
        if($d['status']==='issued')echo '<p><a href="?page=correspondence&id='.$id.'&export=pdf">PDF</a> | <a href="?page=correspondence&id='.$id.'&export=docx">Word</a> | <a href="?page=correspondence&id='.$id.'&export=print" target="_blank" rel="noopener">چاپ</a></p>';
        if(in_array($d['status'],['issued','voided'],true)){$v=correspondence_verification($d);echo '<p>شناسه اصالت: <code dir="ltr">'.e($v['code']).'</code> — <a href="?'.e(http_build_query(['page'=>'correspondence','box'=>'verify','number'=>$v['number'],'verification_code'=>$v['code']])).'">استعلام</a></p>';}
        echo '</article>';correspondence_read_receipts($d,$scope,$uid);correspondence_archive_panel($d,$scope,$uid);correspondence_attachment_panel($d,$scope,$uid);echo '<section class="card">';
        if(in_array($d['status'],['pending','approved'],true)&&$d['sender_scope']===$scope&&(int)$d['created_by']===$uid&&can('automation.create'))correspondence_button($id,'withdraw','بازگشت به پیش‌نویس');
        if($d['status']==='issued'&&$d['sender_scope']===$scope&&can('automation.manage_registry'))echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>علت ابطال<input name="reason" required maxlength="1000"></label><button name="action" value="void">ابطال رسمی</button></form>';
        if($d['status']==='pending'&&can('automation.approve')){
            echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>علت رد (در صورت رد)<input name="reason" maxlength="1000"></label><button name="action" value="approve">تأیید</button> <button name="action" value="reject">بازگشت جهت اصلاح</button></form>';
        }
        if($d['status']==='approved'&&$d['sender_scope']===$scope&&can('automation.sign')&&(int)query('SELECT user_id FROM correspondence_issuers WHERE correspondence_id=? AND revision=?',[$id,$d['revision']])->fetchColumn()===$uid){echo '<p>صدور با تأیید داخلی کاربر؛ امضای دیجیتال رمزنگاری‌شده نیست.</p>';correspondence_button($id,'issue','تأیید داخلی و صدور');}
        if($d['status']==='issued'&&can('automation.create'))echo '<a href="?page=correspondence&box=new&reply='.$id.'">پاسخ رسمی</a>';
        foreach(['archive'=>'بایگانی شخصی','trash'=>'حذف از کارتابل','restore'=>'بازیابی','star'=>'تغییر ستاره'] as $action=>$label)if(can(match($action){'archive'=>'automation.archive','trash'=>'automation.delete','restore'=>'automation.restore',default=>'automation.view'}))correspondence_button($id,$action,$label);
        if($d['status']==='issued'&&can('automation.refer')){
            echo '<h3>ارجاع درون سازمانی</h3><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'">';correspondence_select_users(array_filter(correspondence_user_options($scope),fn($u)=>(int)$u['id']!==$uid),'targets');echo '<label>دستور اقدام<input name="instruction" maxlength="1000" required></label><label>مهلت (شمسی)<input name="due_at" placeholder="۱۴۰۵/۰۹/۳۰"></label><button name="action" value="refer">ارجاع</button></form>';
        }
        foreach(query('SELECT * FROM correspondence_referrals WHERE correspondence_id=? AND scope_key=? AND (from_user=? OR to_user=?) ORDER BY id DESC',[$id,$scope,$uid,$uid])->fetchAll() as $r){
            echo '<p>'.e($r['instruction']).' — '.($r['completed_at']?'انجام‌شده':'در انتظار اقدام').'</p>';
            if(!$r['completed_at']&&(int)$r['to_user']===$uid)echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="referral_id" value="'.(int)$r['id'].'"><label>نتیجه اقدام<input name="result_text" required maxlength="1000"></label><button name="action" value="complete">اتمام اقدام</button></form>';
        }
        echo '<h3>یادداشت</h3><form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><textarea name="note" required maxlength="2000"></textarea><label><input type="checkbox" name="personal" value="1"> فقط برای من</label><button name="action" value="note">ثبت یادداشت</button></form></section><section class="card"><h2>گردش نامه</h2>';
        $events=query("SELECT event_type,detail,created_at FROM correspondence_events WHERE correspondence_id=? AND (visibility='shared' OR (scope_key=? AND (visibility='internal' OR (visibility='personal' AND actor_id=?)))) ORDER BY id DESC LIMIT 200",[$id,$scope,$uid])->fetchAll();
        $types=['saved'=>'ذخیره','submitted'=>'ارسال برای تأیید','approve'=>'تأیید','reject'=>'بازگشت','issued'=>'صدور','referred'=>'ارجاع','completed'=>'اتمام اقدام','note'=>'یادداشت','archive'=>'بایگانی','trash'=>'حذف شخصی','restore'=>'بازیابی','star'=>'ستاره','withdrawn'=>'بازگشت به پیش‌نویس','voided'=>'ابطال رسمی','void_reason'=>'علت ابطال','archive_organization'=>'بایگانی سازمانی','unarchive_organization'=>'خروج از بایگانی سازمانی'];
        foreach($events as $event)echo '<p>'.e(jalali_datetime($event['created_at'])).' — '.e($types[$event['event_type']]??$event['event_type']).' '.e($event['detail']??'').'</p>';
        echo '</section>';return;
    }
    $condition=match($view){'sent'=>"m.access_kind='sender' AND d.status='issued'",'drafts'=>"m.access_kind='sender' AND d.status='draft'",'urgent'=>"d.priority='urgent'",'actions'=>"EXISTS(SELECT 1 FROM correspondence_referrals r WHERE r.correspondence_id=d.id AND r.scope_key=m.scope_key AND r.to_user=m.user_id AND r.completed_at IS NULL)",'overdue'=>"EXISTS(SELECT 1 FROM correspondence_referrals r WHERE r.correspondence_id=d.id AND r.scope_key=m.scope_key AND r.to_user=m.user_id AND r.completed_at IS NULL AND r.due_at<CURDATE())",'unread'=>"m.read_at IS NULL AND m.access_kind<>'sender'",'pending'=>"d.status IN ('pending','approved')",'starred'=>'m.starred=1','archive'=>'m.archived_at IS NOT NULL','trash'=>'m.deleted_at IS NOT NULL',default=>"m.access_kind<>'sender'"};
    if($view!=='trash')$condition.=' AND m.deleted_at IS NULL';
    if(!in_array($view,['archive','trash'],true))$condition.=' AND m.archived_at IS NULL';
    try{$filters=correspondence_filter_values($_GET);}catch(RuntimeException $e){echo '<p class="notice">'.e($e->getMessage()).'</p>';$filters=correspondence_filter_values([]);}
    $args=[$scope,$uid,can('automation.view_confidential')?1:0];
    if($filters['q']!==''){$condition.=" AND (d.subject LIKE ? ESCAPE '!' OR d.number LIKE ? ESCAPE '!' OR d.body LIKE ? ESCAPE '!')";$q='%'.str_replace(['!','%','_'],['!!','!%','!_'],registry_import_digits($filters['q'])).'%';array_push($args,$q,$q,$q);}
    foreach(['status','priority','confidentiality'] as $field)if($filters[$field]!==''){$condition.=' AND d.'.$field.'=?';$args[]=$filters[$field];}
    if($filters['direction']!=='')$condition.=$filters['direction']==='external'?" AND EXISTS(SELECT 1 FROM correspondence_recipients r WHERE r.correspondence_id=d.id AND r.recipient_scope<>d.sender_scope)":" AND NOT EXISTS(SELECT 1 FROM correspondence_recipients r WHERE r.correspondence_id=d.id AND r.recipient_scope<>d.sender_scope)";
    if($filters['date_from']!==''){$condition.=' AND d.created_at>=?';$args[]=$filters['date_from'].' 00:00:00';}
    if($filters['date_to']!==''){$condition.=' AND d.created_at<DATE_ADD(?,INTERVAL 1 DAY)';$args[]=$filters['date_to'];}
    echo '<section class="card"><form method="get" class="form-grid"><input type="hidden" name="page" value="correspondence"><input type="hidden" name="box" value="'.e($view).'"><label>موضوع، شماره یا متن<input name="q" value="'.e($filters['q']).'"></label>';
    foreach(['status'=>['وضعیت',$labels],'priority'=>['فوریت',['normal'=>'عادی','urgent'=>'فوری']],'confidentiality'=>['محرمانگی',['normal'=>'عادی','confidential'=>'محرمانه']],'direction'=>['نوع مکاتبه',['internal'=>'داخلی','external'=>'بین‌شرکتی']]] as $key=>[$label,$opts]){
        echo '<label>'.e($label).'<select name="'.$key.'"><option value="">همه</option>';foreach($opts as $val=>$name)echo '<option value="'.e($val).'" '.($filters[$key]===$val?'selected':'').'>'.e($name).'</option>';echo '</select></label>';
    }
    foreach(['date_from'=>'از تاریخ ایجاد','date_to'=>'تا تاریخ ایجاد'] as $key=>$label)echo '<label>'.e($label).'<input name="'.$key.'" placeholder="۱۴۰۵/۰۹/۲۵" value="'.e($filters[$key]===''?'':jalali_datetime($filters[$key],true)).'"></label>';
    echo '<div class="wide"><button>جستجو</button> <a href="?page=correspondence&box='.e($view).'">حذف فیلترها</a></div></form><div class="table-wrap"><table><thead><tr><th>شماره</th><th>موضوع</th><th>وضعیت</th><th>تاریخ</th><th>مهلت</th></tr></thead><tbody>';
    $from=' FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE '.correspondence_access_sql().' AND '.$condition;
    $total=(int)query('SELECT COUNT(*)'.$from,$args)->fetchColumn();$size=50;$pages=max(1,(int)ceil($total/$size));$page=min($pages,$filters['page_no']);$offset=($page-1)*$size;
    $rows=query('SELECT d.id,d.number,d.subject,d.status,d.updated_at,d.due_at,m.read_at,m.starred'.$from.' ORDER BY d.updated_at DESC,d.id DESC LIMIT '.$size.' OFFSET '.$offset,$args)->fetchAll();
    foreach($rows as $r)echo '<tr><td>'.e(fa_digits($r['number']??'—')).'</td><td><a href="?page=correspondence&id='.(int)$r['id'].'">'.e(($r['starred']?'★ ':'').($r['read_at']?'':'● ').$r['subject']).'</a></td><td>'.e($labels[$r['status']]??$r['status']).'</td><td>'.e(jalali_datetime($r['updated_at'])).'</td><td>'.e($r['due_at']?jalali_datetime($r['due_at']):'—').'</td></tr>';
    if(!$rows)echo '<tr><td colspan="5">نامه‌ای یافت نشد.</td></tr>';
    echo '</tbody></table></div><div class="correspondence-nav"><span>تعداد: '.e(fa_digits($total)).' | صفحه '.e(fa_digits($page)).' از '.e(fa_digits($pages)).'</span>';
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
    foreach($rows as $r)echo '<tr><td>'.e($r['name']).'</td><td>'.e(fa_digits($r['number'])).'</td><td><a href="?page=correspondence&id='.(int)$r['id'].'">'.e($r['subject']).'</a></td><td>'.e(jalali_datetime($r['archived_at'])).'</td></tr>';
    if(!$rows)echo '<tr><td colspan="4">نامه‌ای یافت نشد.</td></tr>';
    echo '</tbody></table></div></section>';
}

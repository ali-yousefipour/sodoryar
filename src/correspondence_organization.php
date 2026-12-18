<?php
declare(strict_types=1);
function correspondence_org_ready():bool {
    try{foreach(['organization_units','organization_positions','correspondence_issuers'] as $t)query('SELECT 1 FROM '.$t.' LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function correspondence_org_user(string $scope,int $uid):bool {
    if(!$uid)return false;
    $company=correspondence_scope_company($scope);
    if($company===null)return (bool)query("SELECT 1 FROM users WHERE id=? AND role='superadmin' AND is_active=1",[$uid])->fetchColumn();
    return (bool)query('SELECT 1 FROM users WHERE id=? AND company_id=? AND is_active=1',[$uid,$company])->fetchColumn();
}
function correspondence_org_save(string $scope,array $input,string $action):void {
    require_permission('automation.manage_organization');
    if(!correspondence_org_ready())throw new RuntimeException('مهاجرت ۰۴۶ لازم است.');
    $pdo=db();$pdo->beginTransaction();
    try{
        // Serialize hierarchy edits within the scope (including the initially empty tree).
        $lock='sy_org_'.substr(hash('sha256',config('DB_NAME').':'.$scope),0,40);
        if((int)query('SELECT GET_LOCK(?,5)',[$lock])->fetchColumn()!==1)throw new RuntimeException('ویرایش ساختار در حال اجراست.');
        try{
            if($action==='save_unit'){
                $id=(int)($input['unit_id']??0);$parent=(int)($input['parent_id']??0);
                $name=correspondence_text($input['name']??null,150);
                $manager=(int)($input['manager_id']??0);$deputy=(int)($input['deputy_id']??0);
                foreach([$manager,$deputy] as $u)if($u&&!correspondence_org_user($scope,$u))throw new RuntimeException('کاربر خارج از محدوده سازمانی است.');
                if($manager&&$manager===$deputy)throw new RuntimeException('مدیر و جانشین باید متفاوت باشند.');
                $cursor=$parent;$seen=[];
                while($cursor){
                    if($cursor===$id||isset($seen[$cursor]))throw new RuntimeException('چرخه در ساختار سازمانی مجاز نیست.');
                    $seen[$cursor]=true;
                    $r=query('SELECT parent_id FROM organization_units WHERE id=? AND scope_key=? FOR UPDATE',[$cursor,$scope])->fetch();
                    if(!$r)throw new RuntimeException('واحد بالادست نامعتبر است.');
                    $cursor=(int)$r['parent_id'];
                }
                if($id){
                    if(!query('SELECT id FROM organization_units WHERE id=? AND scope_key=? FOR UPDATE',[$id,$scope])->fetchColumn())throw new RuntimeException('واحد یافت نشد.');
                    query('UPDATE organization_units SET name=?,parent_id=?,manager_id=?,deputy_id=? WHERE id=? AND scope_key=?',[$name,$parent?:null,$manager?:null,$deputy?:null,$id,$scope]);
                }else query('INSERT INTO organization_units(scope_key,name,parent_id,manager_id,deputy_id) VALUES(?,?,?,?,?)',[$scope,$name,$parent?:null,$manager?:null,$deputy?:null]);
            }elseif($action==='save_position'){
                $uid=(int)($input['user_id']??0);$unit=(int)($input['unit_id']??0);
                if(!correspondence_org_user($scope,$uid)||!query('SELECT id FROM organization_units WHERE id=? AND scope_key=?',[$unit,$scope])->fetchColumn())throw new RuntimeException('کاربر یا واحد خارج از محدوده است.');
                $title=correspondence_text($input['title']??null,150);
                query('INSERT INTO organization_positions(scope_key,user_id,unit_id,title) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE unit_id=VALUES(unit_id),title=VALUES(title)',[$scope,$uid,$unit,$title]);
            }else throw new RuntimeException('عملیات ساختار سازمانی نامعتبر است.');
            audit('correspondence.organization.update',$action,correspondence_scope_company($scope));$pdo->commit();
        }finally{query('SELECT RELEASE_LOCK(?)',[$lock]);}
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_org_render(string $scope):void {
    require_permission('automation.manage_organization');
    if(!correspondence_org_ready()){echo '<p class="notice">مهاجرت ۰۴۶ لازم است.</p>';return;}
    $units=query('SELECT * FROM organization_units WHERE scope_key=? ORDER BY name',[$scope])->fetchAll();
    $users=correspondence_user_options($scope);
    $names=array_column($users,'full_name','id');
    $options=function(string $field,int $selected=0,bool $required=false)use($units){echo '<select name="'.e($field).'" '.($required?'required':'').'><option value="">—</option>';foreach($units as $u)echo '<option value="'.(int)$u['id'].'" '.((int)$u['id']===$selected?'selected':'').'>'.e($u['name']).'</option>';echo '</select>';};
    $userSelect=function(string $field,int $selected=0)use($users){echo '<select name="'.e($field).'"><option value="">—</option>';foreach($users as $u)echo '<option value="'.(int)$u['id'].'" '.((int)$u['id']===$selected?'selected':'').'>'.e($u['full_name']).'</option>';echo '</select>';};
    echo '<section class="card"><h2>واحدها و سلسله‌مراتب سازمانی</h2>';
    foreach([['id'=>0,'name'=>'','parent_id'=>null,'manager_id'=>null,'deputy_id'=>null],...$units] as $u){
        echo '<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_unit"><input type="hidden" name="unit_id" value="'.(int)$u['id'].'"><label>نام واحد<input name="name" required maxlength="150" value="'.e($u['name']).'"></label><label>واحد بالادست';$options('parent_id',(int)$u['parent_id']);echo '</label><label>مدیر';$userSelect('manager_id',(int)$u['manager_id']);echo '</label><label>جانشین';$userSelect('deputy_id',(int)$u['deputy_id']);echo '</label><button>'.($u['id']?'ویرایش واحد':'افزودن واحد').'</button></form>';
    }
    echo '</section><section class="card"><h2>سمت کارکنان</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_position"><label>کاربر';$userSelect('user_id');echo '</label><label>واحد';$options('unit_id',0,true);echo '</label><label>سمت<input name="title" required maxlength="150"></label><button>ثبت یا ویرایش سمت</button></form><div class="table-wrap"><table><thead><tr><th>کاربر</th><th>واحد</th><th>سمت</th></tr></thead><tbody>';
    foreach(query('SELECT p.user_id,p.title,u.name FROM organization_positions p JOIN organization_units u ON u.id=p.unit_id AND u.scope_key=p.scope_key WHERE p.scope_key=? ORDER BY u.name,p.title',[$scope])->fetchAll() as $r)echo '<tr><td>'.e($names[$r['user_id']]??'کاربر غیرفعال').'</td><td>'.e($r['name']).'</td><td>'.e($r['title']).'</td></tr>';
    echo '</tbody></table></div></section>';
}
function correspondence_summary(string $scope,int $uid):array {
    $today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $p=[$scope,$uid,can('automation.view_confidential')?1:0];
    $r=query("SELECT COUNT(*) total, COALESCE(SUM(m.access_kind='sender' AND d.status='issued' AND m.archived_at IS NULL),0) sent, COALESCE(SUM(m.access_kind='sender' AND d.status='draft' AND m.archived_at IS NULL),0) drafts, COALESCE(SUM(m.access_kind<>'sender' AND m.archived_at IS NULL),0) received, COALESCE(SUM(m.read_at IS NULL AND m.access_kind<>'sender' AND m.archived_at IS NULL),0) unread, COALESCE(SUM(d.priority='urgent' AND m.archived_at IS NULL),0) urgent, COALESCE(SUM(d.status='pending' AND m.archived_at IS NULL),0) pending, COALESCE(SUM(d.status='approved' AND m.archived_at IS NULL),0) approved FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE ".correspondence_access_sql().' AND m.deleted_at IS NULL',$p)->fetch();
    $actions=query("SELECT COUNT(*) total,COALESCE(SUM(r.completed_at IS NULL),0) open_count,COALESCE(SUM(r.completed_at IS NULL AND r.due_at<?),0) overdue,COALESCE(SUM(r.completed_at IS NOT NULL),0) completed FROM correspondence_referrals r JOIN correspondences d ON d.id=r.correspondence_id JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE ".correspondence_access_sql().' AND r.scope_key=m.scope_key AND r.to_user=m.user_id AND m.deleted_at IS NULL AND m.archived_at IS NULL',[$today,...$p])->fetch();
    $messages=['total'=>0,'unread'=>0];
    if(correspondence_parity_ready())$messages=query('SELECT COUNT(*) total,COALESCE(SUM(read_at IS NULL),0) unread FROM correspondence_message_recipients WHERE scope_key=? AND recipient_id=?',[$scope,$uid])->fetch();
    return $r+$actions+['messages'=>(int)$messages['total'],'message_unread'=>(int)$messages['unread']];
}
function correspondence_render_summary(string $scope,int $uid,?array $summary=null):void {
    $r=$summary??correspondence_summary($scope,$uid);
    echo '<section class="card correspondence-dashboard"><div class="correspondence-section-heading"><div><span class="correspondence-eyebrow">نمای کلی</span><h2>وضعیت کارتابل شما</h2></div><p class="muted">برای باز کردن فهرست هر مورد، روی کارت مربوط بزنید.</p></div><div class="stats correspondence-stats">';
    $links=['sent'=>'sent','received'=>'inbox','drafts'=>'drafts','unread'=>'unread','urgent'=>'urgent','pending'=>'pending','approved'=>'pending','open_count'=>'actions','overdue'=>'overdue','messages'=>'messages','message_unread'=>'messages'];
    foreach(['sent'=>'صادره','received'=>'دریافتی','drafts'=>'پیش‌نویس','messages'=>'پیام‌های دریافتی','message_unread'=>'پیام‌های خوانده‌نشده','unread'=>'خوانده‌نشده','urgent'=>'فوری','pending'=>'در انتظار تأیید','approved'=>'آماده صدور','open_count'=>'اقدامات باز','overdue'=>'اقدامات معوق','completed'=>'اقدامات تکمیل‌شده'] as $k=>$label){
        $content='<span>'.e($label).'</span><b>'.e(fa_digits((int)($r[$k]??0))).'</b>';
        if(isset($links[$k]))echo '<a class="stat correspondence-stat" href="?page=correspondence&amp;box='.e($links[$k]).'">'.$content.'<small>مشاهده فهرست</small></a>';
        else echo '<article class="stat correspondence-stat">'.$content.'</article>';
    }
    echo '</div></section>';
    if(!can('automation.view_reports'))return;
    // Aggregate counts only; never select letter bodies or subjects from other mailboxes.
    $conf=can('automation.view_confidential')?1:0;
    $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran'));
    $periods=correspondence_jalali_months($now);
    $rows=[];
    foreach($periods as $p){
        $counts=query("SELECT COUNT(DISTINCT CASE WHEN d.sender_scope=? THEN d.id END) sent,COUNT(DISTINCT CASE WHEN d.sender_scope<>? THEN d.id END) received FROM correspondences d WHERE d.status='issued' AND d.issued_at>=? AND d.issued_at<? AND (d.confidentiality='normal' OR ?=1) AND (d.sender_scope=? OR EXISTS(SELECT 1 FROM correspondence_recipients r WHERE r.correspondence_id=d.id AND r.recipient_scope=?))",[$scope,$scope,$p['from'],$p['to'],$conf,$scope,$scope])->fetch();
        $rows[]=['month_key'=>$p['month']]+$counts;
    }
    echo '<section class="card"><h2>گزارش تجمیعی مکاتبات سازمان (۱۲ ماه شمسی)</h2><div class="table-wrap"><table><thead><tr><th>ماه</th><th>صادره</th><th>وارده</th></tr></thead><tbody>';
    foreach($rows as $row)echo '<tr><td>'.e(fa_digits($row['month_key'])).'</td><td>'.e(fa_digits($row['sent'])).'</td><td>'.e(fa_digits($row['received'])).'</td></tr>';
    echo '</tbody></table></div></section>';
}

function correspondence_jalali_months(DateTimeImmutable $now):array {
    [$y,$m]=gregorian_to_jalali((int)$now->format('Y'),(int)$now->format('n'),(int)$now->format('j'));
    $out=[];
    for($i=0;$i<12;$i++){
        $ny=$m===12?$y+1:$y;$nm=$m===12?1:$m+1;
        $out[]=['month'=>sprintf('%04d/%02d',$y,$m),'from'=>jalali_to_gregorian_date(sprintf('%04d/%02d/01',$y,$m)),'to'=>jalali_to_gregorian_date(sprintf('%04d/%02d/01',$ny,$nm))];
        if(--$m===0){$m=12;$y--;}
    }
    return $out;
}

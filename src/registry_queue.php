<?php
declare(strict_types=1);
function registry_queue_ready():bool {
    try{query('SELECT 1 FROM registry_import_queue LIMIT 0');return true;}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function registry_queue_authorized(array $r):bool {
    $u=query('SELECT id,role,company_id,is_active,auth_version FROM users WHERE id=?',[$r['actor_id']])->fetch();
    if(!$u||!(int)$u['is_active']||(int)$u['auth_version']!==(int)$r['actor_auth_version'])return false;
    $c=$r['company_id']===null?null:(int)$r['company_id'];
    if($c!==null&&!query('SELECT 1 FROM companies WHERE id=? AND is_active=1',[$c])->fetchColumn())return false;
    if($u['role']==='superadmin')return true;
    if($c===null||(int)$u['company_id']!==$c||!sodoryar_company_entitlement($c)['allowed'])return false;
    if($u['role']==='company_admin')return true;
    $p=effective_operator_permissions((int)$u['id'],$c);
    return in_array('imports.view',$p,true)&&in_array('imports.execute',$p,true);
}
function registry_queue_submit(string $kind,array $p):int {
    require_permission('imports.execute');
    if(!registry_queue_ready())throw new RuntimeException('مهاجرت ۰۴۷ لازم است.');
    if($kind!=='drivers')registry_reference_kind($kind);
    $ctx=registry_import_context();
    if($p['context']!==$ctx||$p['expires']<time()||!preg_match('/^[a-f0-9]{48}$/D',$p['token']??''))throw new RuntimeException('پیش‌نمایش نامعتبر است.');
    $v=query('SELECT auth_version FROM users WHERE id=?',[$ctx['actor']])->fetchColumn();
    if(!$v)throw new RuntimeException('کاربر معتبر نیست.');
    $payload=json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $db=db();$db->beginTransaction();
    try{
        query('SELECT dataset FROM registry_import_state WHERE dataset=? FOR UPDATE',[$kind])->fetch();
        $old=query('SELECT id,actor_id,company_id FROM registry_import_queue WHERE request_key=?',[$p['token']])->fetch();
        if($old){
            if((int)$old['actor_id']!==$ctx['actor']||($old['company_id']===null?null:(int)$old['company_id'])!==$ctx['company'])throw new RuntimeException('درخواست نامعتبر است.');
            $db->commit();return (int)$old['id'];
        }
        if(query("SELECT id FROM registry_import_queue WHERE dataset=? AND status IN ('queued','processing') LIMIT 1",[$kind])->fetchColumn())throw new RuntimeException('یک عملیات برای این مجموعه در صف است.');
        $total=(int)($p['counts']['new']??0)+(int)($p['counts']['updated']??0);
        query('INSERT INTO registry_import_queue(dataset,company_id,actor_id,actor_auth_version,request_key,payload,processed_count,total_count) VALUES(?,?,?,?,?,?,0,?)',[$kind,$ctx['company'],$ctx['actor'],$v,$p['token'],$payload,$total]);
        $id=(int)$db->lastInsertId();$db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function registry_queue_cancel(int $id):void {
    require_permission('imports.execute');$ctx=registry_import_context();
    if(!query("UPDATE registry_import_queue SET status='cancelled',payload=NULL,finished_at=NOW() WHERE id=? AND actor_id=? AND company_id<=>? AND status='queued'",[$id,$ctx['actor'],$ctx['company']])->rowCount())throw new RuntimeException('فقط عملیات خودتان که هنوز شروع نشده قابل لغو است.');
}
function registry_queue_process_one():bool {
    if(PHP_SAPI!=='cli')throw new LogicException('CLI only');
    $lock='sy_import_'.substr(hash('sha256',config('DB_NAME')),0,40);
    if((int)query('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)return false;
    try{
        query("UPDATE registry_import_queue SET status='queued',started_at=NULL,processed_count=0 WHERE status='processing'");
        $r=query("SELECT * FROM registry_import_queue WHERE status='queued' ORDER BY id LIMIT 1")->fetch();
        if(!$r)return false;
        if(!query("UPDATE registry_import_queue SET status='processing',started_at=NOW() WHERE id=? AND status='queued'",[$r['id']])->rowCount())return true;
        try{
            if(strtotime($r['created_at'])<time()-86400||!registry_queue_authorized($r))throw new RuntimeException('درخواست منقضی شده یا مجوز اجرا تغییر کرده است.');
            $p=json_decode($r['payload'],true,64,JSON_THROW_ON_ERROR);
            $ctx=['actor'=>(int)$r['actor_id'],'company'=>$r['company_id']===null?null:(int)$r['company_id']];
            if($p['context']!==$ctx||($r['dataset']!=='drivers'&&$p['kind']!==$r['dataset']))throw new RuntimeException('اطلاعات صف ناسازگار است.');
            $finish=function(int $job)use($r):void{
                if(!query("UPDATE registry_import_queue SET status='completed',processed_count=total_count,job_id=?,payload=NULL,finished_at=NOW() WHERE id=? AND status='processing'",[$job,$r['id']])->rowCount())throw new RuntimeException('وضعیت صف تغییر کرده است.');
            };
            $progress=static function(int $done,int $total)use($r):void{
                static $progressDb=null;
                if(!$progressDb){$dsn=sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',config('DB_HOST','localhost'),config('DB_PORT','3306'),config('DB_NAME'));$progressDb=new PDO($dsn,config('DB_USER'),config('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);$progressDb->exec("SET time_zone = '+03:30'");}
                $st=$progressDb->prepare("UPDATE registry_import_queue SET processed_count=LEAST(total_count,?) WHERE id=? AND status='processing'");$st->execute([max(0,min($done,$total)),$r['id']]);
            };
            $p['expires']=time()+60;
            if($r['dataset']==='drivers')registry_import_apply_context($p,$ctx,$finish,$progress);
            elseif($r['dataset']==='vehicles'&&isset($p['bundle']))registry_reference_apply_vehicle_bundle($p,$ctx,$finish,$progress);
            else registry_reference_apply_context($p,$ctx,$finish,$progress);
        }catch(Throwable $e){
            if(db()->inTransaction())db()->rollBack();
            query("UPDATE registry_import_queue SET status='failed',processed_count=0,payload=NULL,error_message=?,finished_at=NOW() WHERE id=? AND status='processing'",['پردازش ناموفق یا مجوز منقضی شده است؛ پیش‌نمایش جدید تهیه کنید.',$r['id']]);
        }
        return true;
    }finally{query('SELECT RELEASE_LOCK(?)',[$lock]);}
}
function registry_queue_panel(string $kind):void {
    if(!registry_queue_ready()||(!can('imports.history.view')&&!can('imports.execute')))return;
    $ctx=registry_import_context();$params=[$kind];$where='';
    if(!can('imports.history.view')||!is_super()){$where=' AND company_id<=>? AND actor_id=?';array_push($params,$ctx['company'],$ctx['actor']);}
    $rows=query('SELECT id,company_id,actor_id,status,processed_count,total_count,job_id,error_message,created_at FROM registry_import_queue WHERE dataset=?'.$where.' ORDER BY id DESC LIMIT 30',$params)->fetchAll();
    if(!$rows)return;
    $active=false;
    echo '<section class="card sy-import-queue"><h2>صف پردازش ایمپورت</h2><p>تعداد نمایش‌داده‌شده، تعداد ردیف‌هایی است که worker واقعاً ثبت کرده است. <a href="?page='.($kind==='drivers'?'registry_import':'registry_reference&kind='.e($kind)).'">تازه‌سازی وضعیت</a></p><div class="table-wrap"><table><thead><tr><th>شناسه</th><th>زمان</th><th>ردیف‌های ثبت‌شده</th><th>پیشرفت</th><th>وضعیت واقعی</th><th>نتیجه</th></tr></thead><tbody>';
    $labels=['queued'=>'در انتظار','processing'=>'در حال پردازش','completed'=>'ثبت موفق','failed'=>'ناموفق','cancelled'=>'لغو'];
    foreach($rows as $r){
        $total=(int)$r['total_count'];$done=min($total,(int)$r['processed_count']);$percent=$total>0?(int)floor(100*$done/$total):($r['status']==='completed'?100:0);
        if(in_array($r['status'],['queued','processing'],true))$active=true;
        echo '<tr><td>'.e(fa_digits($r['id'])).'</td><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.e(fa_digits($done).' از '.fa_digits($total)).'</td><td><div class="sy-import-queue-progress"><progress max="100" value="'.(int)$percent.'" aria-label="پیشرفت ایمپورت '.e(fa_digits($percent)).' درصد"></progress><span>'.e(fa_digits($percent)).'٪</span></div></td><td>'.e($labels[$r['status']]).'</td><td>'.e($r['error_message']??($r['job_id']?'عملیات '.fa_digits($r['job_id']):'—'));
        if($r['status']==='queued'&&(int)$r['actor_id']===$ctx['actor']&&can('imports.execute'))echo '<form method="post">'.csrf_field().'<input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="queue_id" value="'.(int)$r['id'].'"><button name="action" value="cancel_queue">لغو</button></form>';
        echo '</td></tr>';
    }
    echo '</tbody></table></div>'.($active?'<p class="sy-import-queue__refresh" role="status">وضعیت هر ۳ ثانیه به‌روز می‌شود؛ تعداد پردازش‌شده از پایگاه داده خوانده می‌شود.</p>':'').'</section>';
    if($active)echo '<span data-import-queue-active="true" hidden></span>';
}

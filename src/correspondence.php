<?php
declare(strict_types=1);
function correspondence_ready():bool {
    foreach(['correspondence_registries','correspondence_sequences','correspondences','correspondence_recipients','correspondence_mailbox','correspondence_approvals','correspondence_events','correspondence_referrals','correspondence_versions','correspondence_attachments','correspondence_issuers','correspondence_rich_content','correspondence_notifications','correspondence_archive_folders','correspondence_archive_entries'] as $table){
        try{query('SELECT 1 FROM '.$table.' LIMIT 0');}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
    }
    return true;
}
function correspondence_parity_ready():bool {
    try{
        foreach(['correspondence_templates','correspondence_messages','correspondence_message_recipients'] as $table)query('SELECT 1 FROM '.$table.' LIMIT 0');
        query('SELECT abstract,priority,confidentiality,paper_circulation FROM correspondence_templates LIMIT 0');
        query('SELECT letter_kind,composition_mode,abstract,paper_circulation,forwarded_from_id FROM correspondences LIMIT 0');
        query('SELECT note FROM correspondence_personal_notes LIMIT 0');
        return true;
    }catch(PDOException $e){if(in_array($e->getCode(),['42S02','42S22'],true))return false;throw $e;}
}
function correspondence_private_note(int $id,int $uid):string {
    $note=query('SELECT note FROM correspondence_personal_notes WHERE correspondence_id=? AND user_id=? LIMIT 1',[$id,$uid])->fetchColumn();
    return is_string($note)?$note:'';
}
function correspondence_context():array {
    $u=require_login();
    $scope=is_super()&&empty($_SESSION['selected_company'])?'global':'c:'.tenant_id();
    return [$scope,(int)$u['id']];
}
function correspondence_text(mixed $v,int $max,bool $required=true):string {
    if(!is_string($v)||!preg_match('//u',$v)||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$v))throw new RuntimeException('متن نامعتبر است.');
    $v=trim($v);
    if(($required&&$v==='')||mb_strlen($v)>$max)throw new RuntimeException('طول متن نامعتبر است.');
    return $v;
}
function correspondence_date(mixed $v):?string {
    if($v===null||$v==='')return null;
    if(is_string($v))$v=registry_import_digits(trim($v));
    if(is_string($v)&&preg_match('/^1[34]\d{2}[\/-]/D',$v))$v=jalali_to_gregorian_date($v);
    if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v))throw new RuntimeException('تاریخ معتبر نیست.');
    [$y,$m,$d]=array_map('intval',explode('-',$v));
    if(!checkdate($m,$d,$y))throw new RuntimeException('تاریخ معتبر نیست.');
    return $v;
}
function correspondence_scope_company(string $scope):?int {
    if($scope==='global')return null;
    if(!preg_match('/^c:([1-9][0-9]{0,17})$/D',$scope,$m))throw new RuntimeException('محدوده سازمانی نامعتبر است.');
    return (int)$m[1];
}
function correspondence_template_rows(string $scope,int $uid):array {
    return query('SELECT id,title,description,subject,body,body_html,abstract,priority,confidentiality,paper_circulation,updated_at FROM correspondence_templates WHERE scope_key=? AND user_id=? ORDER BY updated_at DESC,id DESC LIMIT 100',[$scope,$uid])->fetchAll();
}
function correspondence_template_save(string $scope,int $uid,array $input):int {
    require_permission('automation.create');
    $title=correspondence_text($input['template_title']??$input['subject']??null,120);
    $description=correspondence_text($input['template_description']??'',500,false);
    $subject=correspondence_text($input['subject']??null,250);
    $abstract=correspondence_text($input['abstract']??'',2000,false);
    $priority=$input['priority']??'normal';$confidentiality=$input['confidentiality']??'normal';
    if(!in_array($priority,['normal','urgent','immediate'],true)||!in_array($confidentiality,['normal','confidential','secret'],true))throw new RuntimeException('طبقه‌بندی قالب نامعتبر است.');
    if($confidentiality!=='normal')require_permission('automation.view_confidential');
    $paperInput=$input['paper_circulation']??'0';if(!is_string($paperInput)&&!is_int($paperInput))throw new RuntimeException('وضعیت گردش کاغذی قالب نامعتبر است.');$paperValue=(string)$paperInput;if(!in_array($paperValue,['0','1'],true))throw new RuntimeException('وضعیت گردش کاغذی قالب نامعتبر است.');$paperCirculation=(int)$paperValue;
    if(isset($input['body_html'])&&is_string($input['body_html'])&&trim($input['body_html'])!==''){
        $rich=correspondence_clean_html($input['body_html']);$body=correspondence_text($rich['plain'],50000);$html=$rich['html'];
    }else{$body=correspondence_text($input['body']??null,50000);$html='<p>'.nl2br(e($body)).'</p>';}
    query('INSERT INTO correspondence_templates(scope_key,user_id,title,description,subject,body,body_html,abstract,priority,confidentiality,paper_circulation) VALUES(?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE description=VALUES(description),subject=VALUES(subject),body=VALUES(body),body_html=VALUES(body_html),abstract=VALUES(abstract),priority=VALUES(priority),confidentiality=VALUES(confidentiality),paper_circulation=VALUES(paper_circulation),updated_at=CURRENT_TIMESTAMP',[$scope,$uid,$title,$description,$subject,$body,$html,$abstract,$priority,$confidentiality,$paperCirculation]);
    audit('correspondence.template.save',$title,correspondence_scope_company($scope));
    return (int)query('SELECT id FROM correspondence_templates WHERE scope_key=? AND user_id=? AND title=?',[$scope,$uid,$title])->fetchColumn();
}
function correspondence_template_delete(string $scope,int $uid,int $templateId):void {
    require_permission('automation.create');
    if($templateId<1||query('DELETE FROM correspondence_templates WHERE id=? AND scope_key=? AND user_id=?',[$templateId,$scope,$uid])->rowCount()!==1)throw new RuntimeException('قالب شخصی پیدا نشد یا قابل حذف نیست.');
    audit('correspondence.template.delete',(string)$templateId,correspondence_scope_company($scope));
}
function correspondence_message_send(string $scope,int $uid,array $input):int {
    require_permission('automation.send_internal');
    $subject=correspondence_text($input['subject']??null,250);
    $body=correspondence_text($input['body']??null,20000);
    $targets=$input['to']??[];
    if(!is_array($targets)||!$targets||count($targets)>100)throw new RuntimeException('حداقل یک گیرنده و حداکثر ۱۰۰ گیرنده مجاز است.');
    $ids=[];
    foreach($targets as $target){
        if(!is_string($target)||!preg_match('/^[1-9][0-9]{0,17}$/D',$target))throw new RuntimeException('گیرنده پیام نامعتبر است.');
        $id=(int)$target;
        if(!correspondence_user_allowed($scope,$id,'automation.receive'))throw new RuntimeException('یکی از گیرندگان پیام فعال یا مجاز نیست.');
        $ids[$id]=$id;
    }
    if(!$ids)throw new RuntimeException('حداقل یک گیرنده انتخاب کنید.');
    $pdo=db();$pdo->beginTransaction();
    try{
        query('INSERT INTO correspondence_messages(scope_key,sender_id,subject,body) VALUES(?,?,?,?)',[$scope,$uid,$subject,$body]);
        $messageId=(int)$pdo->lastInsertId();
        foreach($ids as $recipient)query('INSERT INTO correspondence_message_recipients(message_id,scope_key,recipient_id) VALUES(?,?,?)',[$messageId,$scope,$recipient]);
        $pdo->commit();audit('correspondence.message.send',(string)$messageId,correspondence_scope_company($scope));return $messageId;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_user_allowed(string $scope,int $uid,string $permission,bool $confidential=false):bool {
    $company=correspondence_scope_company($scope);
    $u=query('SELECT u.id,u.role,u.company_id,u.is_active,c.is_active AS company_active FROM users u LEFT JOIN companies c ON c.id=u.company_id WHERE u.id=?',[$uid])->fetch();
    if(!$u||!(int)$u['is_active'])return false;
    if($company===null)return $u['role']==='superadmin';
    if((int)$u['company_id']!==$company||!(int)$u['company_active']||$u['role']==='superadmin')return false;
    if($u['role']==='company_admin')return true;
    $permissions=effective_operator_permissions($uid,$company);
    return in_array('automation.view',$permissions,true)&&in_array($permission,$permissions,true)&&(!$confidential||in_array('automation.view_confidential',$permissions,true));
}
function correspondence_access_sql():string {
    return 'm.scope_key=? AND m.user_id=? AND (d.confidentiality=\'normal\' OR ?=1) AND (d.status IN (\'issued\',\'voided\') OR d.sender_scope=m.scope_key)';
}
function correspondence_get(int $id,string $scope,int $uid,bool $lock=false):array {
    $r=query('SELECT d.*,m.access_kind,m.read_at,m.archived_at,m.deleted_at,m.starred FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE d.id=? AND '.correspondence_access_sql().($lock?' FOR UPDATE':''),[$id,$scope,$uid,can('automation.view_confidential')?1:0])->fetch();
    if(!$r)throw new RuntimeException('نامه یافت نشد یا در محدوده دسترسی شما نیست.');
    $r['letter_kind']=$r['letter_kind']??'outgoing';$r['composition_mode']=$r['composition_mode']??'typed';
    return $r;
}
function correspondence_event(int $id,string $scope,int $uid,string $type,string $visibility='internal',?string $detail=null):void {
    query('INSERT INTO correspondence_events(correspondence_id,scope_key,actor_id,event_type,visibility,detail) VALUES(?,?,?,?,?,?)',[$id,$scope,$uid,$type,$visibility,$detail]);
}
function correspondence_grant(int $id,string $scope,int $uid,string $kind):void {
    query('INSERT INTO correspondence_mailbox(correspondence_id,scope_key,user_id,access_kind) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE correspondence_id=correspondence_id',[$id,$scope,$uid,$kind]);
}
function correspondence_recipients(string $scope,array $to,array $cc,bool $confidential):array {
    if(count($to)+count($cc)>100||!$to)throw new RuntimeException('حداقل یک گیرنده اصلی و حداکثر ۱۰۰ گیرنده مجاز است.');
    $out=[];
    foreach(['to'=>$to,'cc'=>$cc] as $kind=>$items)foreach($items as $item){
        if(!is_string($item))throw new RuntimeException('گیرنده نامعتبر است.');
        if(preg_match('/^u:([1-9][0-9]{0,17})$/D',$item,$m)){
            require_permission('automation.send_internal');$dest=$scope;$uid=(int)$m[1];
        }elseif(preg_match('/^s:(global|c:[1-9][0-9]{0,17})$/D',$item,$m)){
            require_permission('automation.send_external');$dest=$m[1];
            if($dest===$scope)throw new RuntimeException('گیرنده درون سازمان را از فهرست کارکنان انتخاب کنید.');
            $uid=(int)query('SELECT desk_user_id FROM correspondence_registries WHERE scope_key=?',[$dest])->fetchColumn();
        }else throw new RuntimeException('گیرنده نامعتبر است.');
        if(!$uid||!correspondence_user_allowed($dest,$uid,'automation.receive',$confidential))throw new RuntimeException('گیرنده فعال و مجاز نیست.');
        $key=$dest.':'.$uid;
        if(!isset($out[$key]))$out[$key]=[$dest,$uid,$kind];
    }
    return array_values($out);
}
function correspondence_save(string $scope,int $uid,array $input):int {
    require_permission('automation.create');if(!correspondence_parity_ready())throw new RuntimeException('برای ایجاد یا ویرایش نامه، مهاجرت‌های ۰۵۴ تا ۰۵۶ باید اجرا شوند.');
    $subject=correspondence_text($input['subject']??null,250);
    $abstract=correspondence_text($input['abstract']??'',2000,false);
    $personalNote=array_key_exists('personal_note',$input)?correspondence_text($input['personal_note'],2000,false):null;
    $paperValue=$input['paper_circulation']??'0';
    if((!is_string($paperValue)&&!is_int($paperValue))||!in_array((string)$paperValue,['0','1'],true))throw new RuntimeException('وضعیت گردش کاغذی نامعتبر است.');
    $paperCirculation=(int)$paperValue;
    $rich=null;
    if(isset($input['body_html'])&&is_string($input['body_html'])&&trim($input['body_html'])!==''){$rich=correspondence_clean_html($input['body_html']);$body=correspondence_text($rich['plain'],50000);}
    else $body=correspondence_text($input['body']??null,50000);
    $priority=$input['priority']??'normal';$conf=$input['confidentiality']??'normal';$letterKind=$input['letter_kind']??'outgoing';$compositionMode=$input['composition_mode']??'typed';
    if(!in_array($priority,['normal','urgent','immediate'],true)||!in_array($conf,['normal','confidential','secret'],true)||!in_array($letterKind,['internal','outgoing'],true)||!in_array($compositionMode,['typed','scanned'],true))throw new RuntimeException('طبقه‌بندی نامعتبر است.');
    if($letterKind==='internal')require_permission('automation.send_internal');
    if($conf!=='normal')require_permission('automation.view_confidential');
    $due=correspondence_date($input['due_at']??null);
    $forwardRaw=$input['forwarded_from_id']??'0';if(!is_string($forwardRaw)&&!is_int($forwardRaw))throw new RuntimeException('شناسه نامه مبنا نامعتبر است.');$forwardDigits=registry_import_digits((string)$forwardRaw);if(!preg_match('/^(?:0|[1-9][0-9]{0,17})$/D',$forwardDigits))throw new RuntimeException('شناسه نامه مبنا نامعتبر است.');$forwardedFrom=(int)$forwardDigits;
    $id=(int)($input['id']??0);$related=(int)($input['related_id']??0);
    $pdo=db();$pdo->beginTransaction();
    try{
        if($related){
            $parent=correspondence_get($related,$scope,$uid);
            if($parent['status']!=='issued')throw new RuntimeException('فقط نامه صادرشده قابل پاسخ است.');
            $levels=['normal'=>0,'confidential'=>1,'secret'=>2];
            if(($levels[$parent['confidentiality']??'normal']??0)>($levels[$conf]??0))throw new RuntimeException('سطح محرمانگی پاسخ یا نامه پیرو نباید از نامه مرتبط پایین‌تر باشد.');
        }
        if($id){
            $d=correspondence_get($id,$scope,$uid,true);
            if($d['status']!=='draft'||$d['sender_scope']!==$scope||(int)$d['created_by']!==$uid||(int)$d['revision']!==(int)($input['revision']??0))throw new RuntimeException('نامه تغییر کرده یا قابل ویرایش نیست.');
            $storedForward=(int)($d['forwarded_from_id']??0);
            if($storedForward>0&&$forwardedFrom>0&&$forwardedFrom!==$storedForward)throw new RuntimeException('نامه مبنای ارجاع در پیش‌نویس ذخیره‌شده قابل تغییر نیست.');
            if($forwardedFrom===0)$forwardedFrom=$storedForward;
            query('UPDATE correspondences SET subject=?,body=?,abstract=?,letter_kind=?,composition_mode=?,priority=?,confidentiality=?,paper_circulation=?,due_at=?,related_id=?,forwarded_from_id=?,revision=revision+1 WHERE id=?',[$subject,$body,$abstract,$letterKind,$compositionMode,$priority,$conf,$paperCirculation,$due,$related?:null,$forwardedFrom?:null,$id]);
            query('DELETE FROM correspondence_recipients WHERE correspondence_id=?',[$id]);
        }else{
            query('INSERT INTO correspondences(sender_scope,created_by,subject,body,abstract,letter_kind,composition_mode,priority,confidentiality,paper_circulation,due_at,related_id,forwarded_from_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[$scope,$uid,$subject,$body,$abstract,$letterKind,$compositionMode,$priority,$conf,$paperCirculation,$due,$related?:null,$forwardedFrom?:null]);
            $id=(int)$pdo->lastInsertId();correspondence_grant($id,$scope,$uid,'sender');
        }
        if($forwardedFrom){
            $source=correspondence_get($forwardedFrom,$scope,$uid);
            if($source['status']!=='issued')throw new RuntimeException('فقط نامه صادرشده را می‌توان پیرو کرد.');
            $levels=['normal'=>0,'confidential'=>1,'secret'=>2];
            if(($levels[$source['confidentiality']??'normal']??0)>($levels[$conf]??0))throw new RuntimeException('سطح محرمانگی نامه ارجاع‌شده را نمی‌توان کاهش داد.');
        }
        if($rich)query('INSERT INTO correspondence_rich_content(correspondence_id,html) VALUES(?,?) ON DUPLICATE KEY UPDATE html=VALUES(html)',[$id,$rich['html']]);
        else query('DELETE FROM correspondence_rich_content WHERE correspondence_id=?',[$id]);
        if($personalNote!==null){
            if($personalNote==='')query('DELETE FROM correspondence_personal_notes WHERE correspondence_id=? AND user_id=?',[$id,$uid]);
            else query('INSERT INTO correspondence_personal_notes(correspondence_id,user_id,note) VALUES(?,?,?) ON DUPLICATE KEY UPDATE note=VALUES(note),updated_at=CURRENT_TIMESTAMP',[$id,$uid,$personalNote]);
        }
        $to=$input['to']??[];$cc=$input['cc']??[];
        if(!is_array($to)||!is_array($cc))throw new RuntimeException('گیرندگان نامعتبرند.');
        if($to||$cc){
            $recipients=correspondence_recipients($scope,$to,$cc,$conf!=='normal');$hasExternal=false;
            foreach($recipients as $recipient){if($recipient[0]!==$scope)$hasExternal=true;query('INSERT INTO correspondence_recipients(correspondence_id,recipient_scope,recipient_user_id,recipient_kind) VALUES(?,?,?,?)',[$id,...$recipient]);}
            if($letterKind==='internal'&&$hasExternal)throw new RuntimeException('نامه داخلی فقط می‌تواند به کارکنان همین سازمان ارسال شود.');
        }
        correspondence_event($id,$scope,$uid,'saved');
        $pdo->commit();return $id;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_snapshot(array $d):void {
    $recipients=query('SELECT recipient_scope,recipient_user_id,recipient_kind FROM correspondence_recipients WHERE correspondence_id=? ORDER BY recipient_scope,recipient_user_id',[$d['id']])->fetchAll();
    if(!array_filter($recipients,fn($r)=>$r['recipient_kind']==='to'))throw new RuntimeException('گیرنده اصلی تعیین نشده است.');
    $attachments=query('SELECT id,original_name,sha256,byte_size FROM correspondence_attachments WHERE correspondence_id=? ORDER BY id',[$d['id']])->fetchAll();
    if(($d['composition_mode']??'typed')==='scanned'&&!$attachments)throw new RuntimeException('برای نامه اسکن‌شده، پیش از ارسال تصویر یا فایل سند را پیوست کنید.');
    $snapshot=['subject'=>$d['subject'],'abstract'=>$d['abstract']??'','body'=>$d['body'],'letter_kind'=>$d['letter_kind'],'composition_mode'=>$d['composition_mode'],'body_html'=>correspondence_rich_html($d),'priority'=>$d['priority'],'confidentiality'=>$d['confidentiality'],'paper_circulation'=>(int)($d['paper_circulation']??0),'due_at'=>$d['due_at'],'related_id'=>$d['related_id'],'forwarded_from_id'=>$d['forwarded_from_id']??null,'recipients'=>$recipients,'attachments'=>$attachments];
    query('INSERT INTO correspondence_versions(correspondence_id,revision,snapshot_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE correspondence_id=correspondence_id',[$d['id'],$d['revision'],json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
}
function correspondence_transition(string $scope,int $uid,int $id,string $action,array $input):void {
    $pdo=db();$pdo->beginTransaction();
    try{
        $d=correspondence_get($id,$scope,$uid,true);
        $owner=$d['sender_scope']===$scope&&(int)$d['created_by']===$uid;
        $conf=$d['confidentiality']!=='normal';
        if($action==='submit'){
            require_permission('automation.create');
            if(!$owner||$d['status']!=='draft')throw new RuntimeException('فقط ایجادکننده می‌تواند پیش‌نویس را ارسال کند.');
            $issuer=(int)($input['issuer_id']??$uid);
            if(!correspondence_user_allowed($scope,$issuer,'automation.sign',$conf))throw new RuntimeException('مسئول صدور مجاز تعیین نشده است.');
            query('INSERT INTO correspondence_issuers(correspondence_id,revision,user_id) VALUES(?,?,?)',[$id,$d['revision'],$issuer]);
            correspondence_snapshot($d);
            $steps=$input['approvers']??[];if(!is_array($steps)||count($steps)>10)throw new RuntimeException('گردش تأیید نامعتبر است.');
            $steps=array_values(array_unique(array_map('intval',$steps)));
            foreach($steps as $i=>$approver){
                if($approver===$uid||!correspondence_user_allowed($scope,$approver,'automation.approve',$conf))throw new RuntimeException('تأییدکننده نامعتبر است.');
                query('INSERT INTO correspondence_approvals(correspondence_id,revision,step_number,approver_id) VALUES(?,?,?,?)',[$id,$d['revision'],$i+1,$approver]);
            }
            if($steps){correspondence_grant($id,$scope,$steps[0],'approver');correspondence_notice_for($id,$scope,$steps[0],'approval',(string)$d['revision']);}
            else{correspondence_grant($id,$scope,$issuer,'approver');correspondence_notice_for($id,$scope,$issuer,'signature',(string)$d['revision']);}
            query('UPDATE correspondences SET status=? WHERE id=?',[$steps?'pending':'approved',$id]);
            correspondence_event($id,$scope,$uid,'submitted');
        }elseif(in_array($action,['approve','reject'],true)){
            require_permission('automation.approve');
            if($d['status']!=='pending'||$d['sender_scope']!==$scope)throw new RuntimeException('نامه در انتظار تأیید نیست.');
            $step=query('SELECT * FROM correspondence_approvals WHERE correspondence_id=? AND revision=? AND decision=\'waiting\' ORDER BY step_number LIMIT 1 FOR UPDATE',[$id,$d['revision']])->fetch();
            if(!$step||(int)$step['approver_id']!==$uid)throw new RuntimeException('این مرحله به شما اختصاص ندارد.');
            $reason=$action==='reject'?correspondence_text($input['reason']??null,1000):null;
            query('UPDATE correspondence_approvals SET decision=?,decided_at=NOW(),reason=? WHERE correspondence_id=? AND revision=? AND step_number=?',[$action==='approve'?'approved':'rejected',$reason,$id,$d['revision'],$step['step_number']]);
            if($action==='reject'){
                query('UPDATE correspondences SET status=\'draft\',revision=revision+1 WHERE id=?',[$id]);
                query('DELETE FROM correspondence_mailbox WHERE correspondence_id=? AND access_kind=\'approver\'',[$id]);
                correspondence_notice_for($id,$scope,(int)$d['created_by'],'rejected',(string)$d['revision']);
            }else{
                $next=query('SELECT approver_id FROM correspondence_approvals WHERE correspondence_id=? AND revision=? AND decision=\'waiting\' ORDER BY step_number LIMIT 1',[$id,$d['revision']])->fetchColumn();
                if($next){correspondence_grant($id,$scope,(int)$next,'approver');correspondence_notice_for($id,$scope,(int)$next,'approval',$d['revision'].':'.$step['step_number']);}
                else {
                    $issuer=(int)query('SELECT user_id FROM correspondence_issuers WHERE correspondence_id=? AND revision=?',[$id,$d['revision']])->fetchColumn();
                    if(!$issuer||!correspondence_user_allowed($scope,$issuer,'automation.sign',$conf))throw new RuntimeException('مسئول صدور دیگر مجاز نیست؛ نامه باید بازگردانده شود.');
                    correspondence_grant($id,$scope,$issuer,'approver');correspondence_notice_for($id,$scope,$issuer,'signature',(string)$d['revision']);
                    query('UPDATE correspondences SET status=\'approved\' WHERE id=?',[$id]);
                }
            }
            correspondence_event($id,$scope,$uid,$action,'internal',$reason);
        }elseif($action==='issue'){
            require_permission('automation.sign');
            if($d['sender_scope']!==$scope||$d['status']!=='approved')throw new RuntimeException('نامه آماده صدور نیست.');
            if((int)query('SELECT user_id FROM correspondence_issuers WHERE correspondence_id=? AND revision=?',[$id,$d['revision']])->fetchColumn()!==$uid)throw new RuntimeException('صدور فقط توسط مسئول تعیین‌شده مجاز است.');
            $recipients=query('SELECT * FROM correspondence_recipients WHERE correspondence_id=?',[$id])->fetchAll();
            foreach($recipients as $r){
                require_permission($r['recipient_scope']===$scope?'automation.send_internal':'automation.send_external');
                if(!correspondence_user_allowed($r['recipient_scope'],(int)$r['recipient_user_id'],'automation.receive',$conf))throw new RuntimeException('یکی از گیرندگان دیگر مجاز نیست.');
                if($r['recipient_scope']!==$scope&&(int)query('SELECT desk_user_id FROM correspondence_registries WHERE scope_key=?',[$r['recipient_scope']])->fetchColumn()!==(int)$r['recipient_user_id'])throw new RuntimeException('دبیرخانه مقصد تغییر کرده است.');
            }
            $hasExternal=false;foreach($recipients as $recipient)if($recipient['recipient_scope']!==$scope)$hasExternal=true;
            if($d['letter_kind']==='internal'&&$hasExternal)throw new RuntimeException('نامه داخلی فقط می‌تواند به کارکنان همین سازمان ارسال شود.');
            $number=null;
            if($d['letter_kind']==='outgoing'){
                $prefix=query('SELECT prefix FROM correspondence_registries WHERE scope_key=?',[$scope])->fetchColumn();
                if($prefix===false)throw new RuntimeException('ابتدا دبیرخانه و پیشوند شماره نامه را تعریف کنید.');
                $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran'));[$year]=gregorian_to_jalali((int)$now->format('Y'),(int)$now->format('m'),(int)$now->format('d'));
                query('INSERT INTO correspondence_sequences(scope_key,registry_year,last_number) VALUES(?,?,0) ON DUPLICATE KEY UPDATE last_number=last_number',[$scope,$year]);
                query('UPDATE correspondence_sequences SET last_number=last_number+1 WHERE scope_key=? AND registry_year=?',[$scope,$year]);
                $serial=(int)query('SELECT last_number FROM correspondence_sequences WHERE scope_key=? AND registry_year=?',[$scope,$year])->fetchColumn();
                $number=$prefix.'/'.$year.'/'.str_pad((string)$serial,6,'0',STR_PAD_LEFT);
            }
            query('UPDATE correspondences SET status=\'issued\',number=?,issued_at=NOW(),issued_by=? WHERE id=?',[$number,$uid,$id]);
            foreach($recipients as $r){correspondence_grant($id,$r['recipient_scope'],(int)$r['recipient_user_id'],'recipient');correspondence_notice_for($id,$r['recipient_scope'],(int)$r['recipient_user_id'],$d['priority']==='normal'?'received':'urgent',(string)$d['revision']);}
            correspondence_event($id,$scope,$uid,'issued','shared');
        }elseif($action==='withdraw'){
            require_permission('automation.create');
            if(!$owner||!in_array($d['status'],['pending','approved'],true))throw new RuntimeException('بازگرداندن نامه مجاز نیست.');
            query("UPDATE correspondences SET status='draft',revision=revision+1 WHERE id=?",[$id]);
            query("DELETE FROM correspondence_mailbox WHERE correspondence_id=? AND access_kind='approver'",[$id]);
            correspondence_event($id,$scope,$uid,'withdrawn','internal');
        }elseif($action==='void'){
            require_permission('automation.manage_registry');
            if($d['sender_scope']!==$scope||$d['status']!=='issued')throw new RuntimeException('ابطال نامه مجاز نیست.');
            $reason=correspondence_text($input['reason']??null,1000);
            query("UPDATE correspondences SET status='voided' WHERE id=?",[$id]);
            foreach(query('SELECT scope_key,user_id FROM correspondence_mailbox WHERE correspondence_id=?',[$id])->fetchAll() as $m)correspondence_notice_for($id,$m['scope_key'],(int)$m['user_id'],'voided',(string)$d['revision']);
            correspondence_event($id,$scope,$uid,'voided','shared');correspondence_event($id,$scope,$uid,'void_reason','internal',$reason);
        }elseif($action==='refer'){
            require_permission('automation.refer');
            if($d['status']!=='issued'||$d['deleted_at']!==null)throw new RuntimeException('نامه قابل ارجاع نیست.');
            $targets=$input['targets']??[];if(!is_array($targets)||!$targets||count($targets)>20)throw new RuntimeException('گیرندگان ارجاع نامعتبرند.');
            $instruction=correspondence_text($input['instruction']??null,1000);$due=correspondence_date($input['due_at']??null);
            foreach(array_unique(array_map('intval',$targets)) as $target){
                if($target===$uid||!correspondence_user_allowed($scope,$target,'automation.receive',$conf))throw new RuntimeException('گیرنده ارجاع مجاز نیست.');
                correspondence_grant($id,$scope,$target,'referral');
                query('INSERT INTO correspondence_referrals(correspondence_id,scope_key,from_user,to_user,instruction,due_at) VALUES(?,?,?,?,?,?)',[$id,$scope,$uid,$target,$instruction,$due]);
                correspondence_notice_for($id,$scope,$target,'referral',(string)$pdo->lastInsertId());
            }
            correspondence_event($id,$scope,$uid,'referred');
        }elseif($action==='complete'){
            $result=correspondence_text($input['result_text']??null,1000);
            if(query('UPDATE correspondence_referrals SET completed_at=NOW(),result_text=? WHERE id=? AND correspondence_id=? AND scope_key=? AND to_user=? AND completed_at IS NULL',[$result,(int)($input['referral_id']??0),$id,$scope,$uid])->rowCount()!==1)throw new RuntimeException('ارجاع فعال متعلق به شما نیست.');
            correspondence_event($id,$scope,$uid,'completed');
        }elseif($action==='note'){
            $note=correspondence_text($input['note']??null,2000);
            correspondence_event($id,$scope,$uid,'note',($input['personal']??'')==='1'?'personal':'internal',$note);
        }elseif($action==='mark_unread'){
            require_permission('automation.view');
            if($d['access_kind']==='sender')throw new RuntimeException('نامه‌های ارسالی در پوشه خوانده‌نشده قرار نمی‌گیرند.');
            query('UPDATE correspondence_mailbox SET read_at=NULL WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
            query('UPDATE correspondence_notifications SET read_at=NULL WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
            correspondence_event($id,$scope,$uid,'mark_unread','personal');
        }elseif(in_array($action,['archive','restore','trash','star'],true)){
            require_permission(match($action){'archive'=>'automation.archive','trash'=>'automation.delete','restore'=>'automation.restore',default=>'automation.view'});
            $update=match($action){'archive'=>'archived_at=NOW()','trash'=>'deleted_at=NOW()','restore'=>'deleted_at=NULL,archived_at=NULL',default=>'starred=1-starred'};
            query('UPDATE correspondence_mailbox SET '.$update.' WHERE correspondence_id=? AND scope_key=? AND user_id=?',[$id,$scope,$uid]);
            correspondence_event($id,$scope,$uid,$action,'personal');
        }else throw new RuntimeException('عملیات نامعتبر است.');
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_registry_save(string $scope,int $uid,array $input):void {
    require_permission('automation.manage_registry');
    $desk=(int)($input['desk_user_id']??0);$prefix=correspondence_text($input['prefix']??null,24);
    if(!preg_match('/^[A-Za-z0-9_-]{1,24}$/D',$prefix)||!correspondence_user_allowed($scope,$desk,'automation.receive'))throw new RuntimeException('پیشوند یا مسئول دبیرخانه نامعتبر است.');
    query('INSERT INTO correspondence_registries(scope_key,desk_user_id,prefix) VALUES(?,?,?) ON DUPLICATE KEY UPDATE desk_user_id=VALUES(desk_user_id),prefix=VALUES(prefix)',[$scope,$desk,$prefix]);
    audit('correspondence.registry.update','Registry configuration changed',correspondence_scope_company($scope));
}
function correspondence_post(string $action):never {
    require_permission('automation.view');if(!correspondence_ready())throw new RuntimeException('ابتدا مهاجرت‌های پایه اتوماسیون را اجرا کنید.');
    [$scope,$uid]=correspondence_context();$id=(int)($_POST['id']??0);
    if(in_array($action,['template_save','template_delete','message_send'],true)&&!correspondence_parity_ready())throw new RuntimeException('برای این عملیات، مهاجرت‌های ۰۵۴ تا ۰۵۶ باید اجرا شوند.');
    if(in_array($action,['attachment_template_add','attachment_template_delete'],true)){
        if($action==='attachment_template_add')correspondence_attachment_template_add($scope,$uid,$_POST,$_FILES['attachment_template']??[]);
        else correspondence_attachment_template_delete($scope,$uid,(int)($_POST['template_id']??0));
        $_SESSION['flash']='عملیات الگوی پیوست انجام شد.';header('Location: ?page=correspondence&box=attachment_templates');exit;
    }
    if($action==='save')$id=correspondence_save($scope,$uid,$_POST);
    elseif($action==='template_save'){correspondence_template_save($scope,$uid,$_POST);header('Location: ?page=correspondence&box=new&tab=templates');exit;}
    elseif($action==='template_delete'){correspondence_template_delete($scope,$uid,(int)($_POST['template_id']??0));header('Location: ?page=correspondence&box=new&tab=templates');exit;}
    elseif($action==='message_send'){correspondence_message_send($scope,$uid,$_POST);header('Location: ?page=correspondence&box=sent_messages');exit;}
    elseif($action==='registry'){correspondence_registry_save($scope,$uid,$_POST);redirect('correspondence','دبیرخانه ذخیره شد.');}
    elseif(in_array($action,['save_unit','save_position'],true)){correspondence_org_save($scope,$_POST,$action);header('Location: ?page=correspondence&box=organization');exit;}
    elseif(in_array($action,['archive_folder','archive_organization','unarchive_organization'],true)){correspondence_archive_manage($scope,$uid,$action,$_POST);if($action==='archive_folder'){header('Location: ?page=correspondence&box=organization_archive');exit;}}
    elseif($action==='add_attachment')correspondence_attachment_add($scope,$uid,$id,$_FILES['attachment']??[]);
    elseif($action==='use_attachment_template')correspondence_attachment_template_use($scope,$uid,$id,(int)($_POST['template_id']??0));
    elseif($action==='remove_attachment')correspondence_attachment_remove($scope,$uid,$id,(int)($_POST['attachment_id']??0));
    else correspondence_transition($scope,$uid,$id,$action,$_POST);
    if($action==='mark_unread'){
        $_SESSION['flash']='نامه برای پیگیری در پوشه خوانده‌نشده قرار گرفت.';
        header('Location: ?page=correspondence&box=unread');exit;
    }
    $_SESSION['flash']='عملیات ثبت شد.';header('Location: ?page=correspondence&id='.$id);exit;
}

function correspondence_verification(array $d):array {
    if(!in_array($d['status'],['issued','voided'],true)||!$d['number'])throw new RuntimeException('نامه هنوز شماره رسمی ندارد.');
    $snapshot=query('SELECT snapshot_json FROM correspondence_versions WHERE correspondence_id=? AND revision=?',[$d['id'],$d['revision']])->fetchColumn();
    if(!is_string($snapshot)||$snapshot==='')throw new RuntimeException('نسخه ثبت‌شده نامه یافت نشد.');
    $hash=hash('sha256',json_encode([(string)$d['sender_scope'],(string)$d['number'],(string)$d['issued_at'],(int)$d['issued_by'],$snapshot],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    return ['code'=>strtoupper(substr($hash,0,32)),'status'=>$d['status'],'number'=>$d['number'],'issued_at'=>$d['issued_at']];
}
function correspondence_verify_lookup(string $scope,int $uid,string $code):?array {
    require_permission('automation.view');
    $code=strtoupper(trim($code));if(!preg_match('/^[A-F0-9]{32}$/D',$code))throw new RuntimeException('شناسه اصالت باید ۳۲ نویسه هگزادسیمال باشد.');
    // Bound lookup to the supplied official number and existing mailbox; never enumerate the database.
    $number=registry_import_digits(trim((string)($_GET['number']??'')));
    if($number===''||mb_strlen($number)>100)throw new RuntimeException('شماره رسمی نامه الزامی است.');
    $rows=query("SELECT d.* FROM correspondences d JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE ".correspondence_access_sql()." AND d.number=? AND d.status IN ('issued','voided') LIMIT 100",[$scope,$uid,can('automation.view_confidential')?1:0,$number])->fetchAll();
    foreach($rows as $row){$v=correspondence_verification($row);if(hash_equals($v['code'],$code))return $v;}
    return null;
}
function correspondence_filter_values(array $input):array {
    $out=['q'=>mb_substr(trim((string)($input['q']??'')),0,100),'record_id'=>'','official_number'=>'','subject'=>'','text'=>'','sender_id'=>'','recipient_id'=>'','status'=>'','priority'=>'','confidentiality'=>'','direction'=>'','read_state'=>'','attachment_state'=>'','date_from'=>'','date_to'=>'','page_no'=>1];
    $recordValue=$input['record_id']??'';$recordId=is_string($recordValue)?registry_import_digits(trim($recordValue)):'';if($recordId!==''&&preg_match('/^[1-9][0-9]{0,17}$/D',$recordId))$out['record_id']=$recordId;
    foreach(['official_number'=>100,'subject'=>100,'text'=>100] as $key=>$limit){$value=$input[$key]??'';if(is_string($value))$out[$key]=mb_substr(trim($value),0,$limit);}
    foreach(['sender_id','recipient_id'] as $key){$raw=$input[$key]??'';if(!is_string($raw))continue;$value=registry_import_digits(trim($raw));if($value!==''&&preg_match('/^[1-9][0-9]{0,17}$/D',$value))$out[$key]=$value;}
    foreach(['status'=>['draft','pending','approved','issued','voided'],'priority'=>['normal','urgent','immediate'],'confidentiality'=>['normal','confidential','secret'],'direction'=>['internal','external']] as $key=>$allowed){
        $v=$input[$key]??'';if(is_string($v)&&in_array($v,$allowed,true))$out[$key]=$v;
    }
    foreach(['read_state'=>['read','unread'],'attachment_state'=>['has','none']] as $key=>$allowed){
        $v=$input[$key]??'';if(is_string($v)&&in_array($v,$allowed,true))$out[$key]=$v;
    }
    foreach(['date_from','date_to'] as $key){$v=$input[$key]??'';if(is_string($v)&&trim($v)!=='')$out[$key]=correspondence_date($v)??'';}
    if($out['date_from']!==''&&$out['date_to']!==''&&$out['date_from']>$out['date_to'])throw new RuntimeException('بازه تاریخ نامعتبر است.');
    $out['page_no']=max(1,min(10000,(int)registry_import_digits((string)($input['page_no']??1))));
    return $out;
}

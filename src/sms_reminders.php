<?php
declare(strict_types=1);
function sms_reminders_ready():bool {
    try{query('SELECT 1 FROM sms_reminder_rules LIMIT 0');query('SELECT 1 FROM sms_reminder_occurrences LIMIT 0');query('SELECT 1 FROM sms_reminder_policy LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function sms_reminder_occurrence_state(array $queue,string $state):void {
    if(($queue['audience_mode']??'')!=='reminder'||!sms_reminders_ready()||!in_array($state,['queued','accepted','unknown','retryable','failed','cancelled'],true))return;
    try{$g=json_decode((string)($queue['document_guard']??''),true,16,JSON_THROW_ON_ERROR);}catch(Throwable){return;}
    if(!is_array($g)||!isset($g['rule_id'],$g['identity_key'],$g['expiry_date']))return;
    query('UPDATE sms_reminder_occurrences SET send_state=? WHERE rule_id=? AND identity_key=? AND expiry_date=? AND campaign_id=?',[$state,$g['rule_id'],$g['identity_key'],$g['expiry_date'],$queue['campaign_id']]);
}
function sms_reminder_save(int $company,int $actor,array $input):void {
    require_permission('sms.reminders.manage');require_permission('sms.send');require_permission('sms.send_bulk');require_permission('customers.view');
    if(!sms_reminders_ready())throw new RuntimeException('مهاجرت ۰۴۵ لازم است.');
    $id=(int)($input['rule_id']??0);$kind=(string)($input['kind']??'');
    if(!in_array($kind,['taxi_license','operation_license','insurance','inspection'],true))throw new RuntimeException('نوع مدرک نامعتبر است.');
    $offset=filter_var(ascii_digits((string)($input['days_before']??'')),FILTER_VALIDATE_INT);
    $limit=filter_var(ascii_digits((string)($input['daily_limit']??'')),FILTER_VALIDATE_INT);
    $gap=filter_var(ascii_digits((string)($input['minimum_gap_days']??'1')),FILTER_VALIDATE_INT);
    if($gap===false||$gap<1||$gap>90)throw new RuntimeException('فاصله مجاز میان پیامک‌ها باید ۱ تا ۹۰ روز باشد.');
    $time=ascii_digits((string)($input['send_time']??''));
    if($offset===false||$offset< -90||$offset>90||$limit===false||$limit<1||$limit>500||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time))throw new RuntimeException('فاصله روز، ساعت یا سقف ارسال نامعتبر است.');
    $template=(int)($input['template_id']??0);
    if(!query('SELECT 1 FROM sms_templates WHERE id=? AND company_id=? AND archived_at IS NULL',[$template,$company])->fetchColumn())throw new RuntimeException('قالب متعلق به شرکت نیست.');
    $lines=$input['lines']??[];if(!is_array($lines))throw new RuntimeException('خطوط نامعتبرند.');
    sms_line_filters($lines);
    $lines=array_values(array_unique($lines));
    if($lines){
        $catalog=sms_line_catalog($company);
        foreach($lines as $line)if(!isset($catalog['shared'][$line])&&!in_array($line,$catalog['local'],true))throw new RuntimeException('خط در فهرست بانک مرکزی یا شرکت موجود نیست.');
    }
    $enabled=($input['enabled']??'')==='1'?1:0;
    if($enabled&&($input['confirm_enable']??'')!=='1')throw new RuntimeException('فعال‌سازی ارسال خودکار نیازمند تأیید صریح است.');
    $pdo=db();$pdo->beginTransaction();
    try{
        query('SELECT company_id FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company]);
        $params=[$actor,$template,$kind,$offset,$time.':00',json_encode($lines,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$limit,$enabled];
        if($id){
            if(!query('SELECT id FROM sms_reminder_rules WHERE id=? AND company_id=? FOR UPDATE',[$id,$company])->fetchColumn())throw new RuntimeException('قانون متعلق به شرکت نیست.');
            query('UPDATE sms_reminder_rules SET actor_id=?,template_id=?,kind=?,days_before=?,send_time=?,line_filter=?,daily_limit=?,enabled=?,revision=revision+1 WHERE id=? AND company_id=?',[...$params,$id,$company]);
        }else{
            query('INSERT INTO sms_reminder_rules(actor_id,template_id,kind,days_before,send_time,line_filter,daily_limit,enabled,company_id) VALUES(?,?,?,?,?,?,?,?,?)',[...$params,$company]);
            $id=(int)$pdo->lastInsertId();
        }
        query('INSERT INTO sms_reminder_policy(rule_id,minimum_gap_days) VALUES(?,?) ON DUPLICATE KEY UPDATE minimum_gap_days=VALUES(minimum_gap_days)',[$id,$gap]);
        audit('sms.reminder.save','rule_id='.$id.' enabled='.$enabled,$company);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function sms_reminder_disable(int $company,int $id):void {
    require_permission('sms.reminders.manage');
    if(!query('UPDATE sms_reminder_rules SET enabled=0,revision=revision+1 WHERE id=? AND company_id=?',[$id,$company])->rowCount())throw new RuntimeException('قانون متعلق به شرکت نیست.');
    audit('sms.reminder.disable','rule_id='.$id,$company);
}
function sms_reminder_rule_authorized(array $rule):bool {
    $company=(int)$rule['company_id'];$actor=(int)$rule['actor_id'];
    if(!sms_worker_authorized(['company_id'=>$company,'actor_id'=>$actor,'kind'=>$rule['kind'],'recipient_count'=>2,'requires_schedule'=>0,'audience_mode'=>'documents']))return false;
    $u=query('SELECT role FROM users WHERE id=?',[$actor])->fetchColumn();
    return in_array($u,['superadmin','company_admin'],true)||in_array('sms.reminders.manage',effective_operator_permissions($actor,$company),true);
}
function sms_reminder_target_date(string $today,int $daysBefore):string {
    return (new DateTimeImmutable($today,new DateTimeZone('Asia/Tehran')))->modify(($daysBefore>=0?'+':'').$daysBefore.' days')->format('Y-m-d');
}
/** A bounded scheduler; runs only from CLI after opt-in and uses the existing persistent queue. */
function sms_reminder_enqueue_rule(int $id,DateTimeImmutable $now):int {
    $today=$now->format('Y-m-d');$clock=$now->format('H:i:s');
    $candidate=query('SELECT * FROM sms_reminder_rules WHERE id=? AND enabled=1',[$id])->fetch();
    if(!$candidate||$clock<$candidate['send_time']||!sms_reminder_rule_authorized($candidate))return 0;
    $company=(int)$candidate['company_id'];$pdo=db();$pdo->beginTransaction();
    try{
        $s=query('SELECT enabled,revision,connection_status,credit_rial,last_check_at FROM company_sms_settings WHERE company_id=? FOR UPDATE',[$company])->fetch();
        $rule=query('SELECT * FROM sms_reminder_rules WHERE id=? AND company_id=? FOR UPDATE',[$id,$company])->fetch();
        if(!$s||!(int)$s['enabled']||$s['connection_status']!=='verified'||!$rule||!(int)$rule['enabled']||$rule['revision']!==$candidate['revision']||!sms_reminder_rule_authorized($rule)){$pdo->commit();return 0;}
        $template=query('SELECT title,body FROM sms_templates WHERE id=? AND company_id=? AND archived_at IS NULL',[$rule['template_id'],$company])->fetch();
        if(!$template){$pdo->commit();return 0;}
        $target=sms_reminder_target_date($today,(int)$rule['days_before']);
        $lines=json_decode($rule['line_filter'],true,16,JSON_THROW_ON_ERROR);
        $aud=sms_document_candidates($company,$rule['kind'],['document_status'=>'range','date_from'=>$target,'date_to'=>$target,'lines'=>$lines],$today);
        $context=sms_audience_context($company);$recipients=[];$segments=0;
        $daily=(int)query('SELECT COUNT(*) FROM sms_reminder_occurrences WHERE rule_id=? AND created_at>=? AND created_at<?',[$id,$today,(new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d')])->fetchColumn();
        $cap=max(0,(int)$rule['daily_limit']-$daily);if($cap===0){$pdo->commit();return 0;}
        $reserved=(int)query("SELECT COALESCE(SUM(segments),0) FROM sms_queue WHERE company_id=? AND scheduled_at>=? AND scheduled_at<? AND status<>'cancelled'",[$company,$today,(new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d')])->fetchColumn();
        $budgetCapacity=sms_budget_capacity($company,$now->format('Y-m-d H:i:s'),$s);
        if($budgetCapacity===0){$pdo->commit();return 0;}
        $gap=(int)(query('SELECT minimum_gap_days FROM sms_reminder_policy WHERE rule_id=?',[$id])->fetchColumn()?:1);
        $recent=sms_document_recent_phones($company,$rule['kind'],array_keys($aud['audience']),$now->modify('-'.$gap.' days')->format('Y-m-d H:i:s'),true);
        foreach($aud['audience'] as $phone=>$values){
            if(isset($recent[$phone]))continue;
            $g=$values['document_guard'];if(!$g['identity_key']||$g['expiry_date']!==$target)continue;
            if(query('SELECT 1 FROM sms_reminder_occurrences WHERE rule_id=? AND identity_key=? AND expiry_date=?',[$id,$g['identity_key'],$target])->fetchColumn())continue;
            try{$text=sms_render_template($template['body'],$values+$context);$info=sms_segment_info($text);}catch(RuntimeException $e){continue;}
            if($info['segments']>SMS_MAX_SEGMENTS||$reserved+$segments+$info['segments']>SMS_DAILY_SEGMENTS||$segments+$info['segments']>$budgetCapacity)continue;
            $g['rule_id']=$id;$g['rule_revision']=(int)$rule['revision'];$g['trigger_date']=$today;
            $recipients[]=['mobile'=>$phone,'message'=>$text,'segments'=>$info['segments'],'document_guard'=>$g];$segments+=$info['segments'];
            if(count($recipients)>=$cap)break;
        }
        if(!$recipients){$pdo->commit();return 0;}
        $request=hash('sha256','reminder:'.$id.':'.$today.':'.json_encode(array_map(fn($r)=>$r['document_guard']['identity_key'],$recipients),JSON_THROW_ON_ERROR));
        $schedule=$now->format('Y-m-d H:i:s');
        query('INSERT INTO sms_campaigns(company_id,actor_id,settings_revision,request_key,kind,audience_mode,requires_schedule,title,template_body,recipient_count,segment_count,scheduled_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$company,$rule['actor_id'],$s['revision'],$request,$rule['kind'],'reminder',0,mb_substr('یادآوری خودکار: '.$template['title'],0,160),$template['body'],count($recipients),$segments,$schedule]);
        $campaign=(int)$pdo->lastInsertId();
        foreach($recipients as $r){
            query('INSERT INTO sms_queue(company_id,campaign_id,mobile,message,segments,scheduled_at,document_guard) VALUES(?,?,?,?,?,?,?)',[$company,$campaign,$r['mobile'],$r['message'],$r['segments'],$schedule,json_encode($r['document_guard'],JSON_THROW_ON_ERROR)]);
            query('INSERT INTO sms_reminder_occurrences(rule_id,identity_key,expiry_date,campaign_id) VALUES(?,?,?,?)',[$id,$r['document_guard']['identity_key'],$target,$campaign]);
        }
        query('INSERT INTO activity_logs(company_id,user_id,action,details) VALUES(?,?,?,?)',[$company,$rule['actor_id'],'sms.reminder.enqueue','rule_id='.$id.' campaign_id='.$campaign.' count='.count($recipients)]);
        $pdo->commit();return count($recipients);
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function sms_reminder_guard_current(array $q):bool {
    try{
        if(!sms_reminders_ready()||!sms_document_guard_current($q))return false;
        $g=json_decode($q['document_guard'],true,16,JSON_THROW_ON_ERROR);
        $r=query('SELECT * FROM sms_reminder_rules WHERE id=? AND company_id=? AND enabled=1',[$g['rule_id']??0,$q['company_id']])->fetch();
        $today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        return $r&&(int)$r['revision']===(int)($g['rule_revision']??0)&&($g['trigger_date']??'')===$today&&sms_reminder_rule_authorized($r);
    }catch(Throwable $e){return false;}
}
function render_sms_reminders(int $company):void {
    require_permission('sms.reminders.manage');require_permission('customers.view');
    if(!sms_reminders_ready()){echo '<p class="notice">مهاجرت ۰۴۵ لازم است.</p>';return;}
    $templates=query('SELECT id,title FROM sms_templates WHERE company_id=? AND archived_at IS NULL ORDER BY title LIMIT 100',[$company])->fetchAll();
    $lines=sms_line_catalog($company);
    echo '<section class="card sy-reminders"><div class="sy-reminders__intro"><div><h2>قوانین یادآوری خودکار مدارک</h2><p>برای هر نوع مدرک، زمان‌بندی و سقف مستقل تعیین کنید. ارسال خودکار فقط پس از فعال‌سازی صریح و اجرای صف سرور انجام می‌شود.</p></div><span class="sy-reminders__status">فعال‌سازی با تأیید صریح</span></div><p class="sy-reminders__hint">عدد مثبت یعنی روزهای پیش از انقضا، صفر یعنی روز انقضا و عدد منفی یعنی روزهای پس از انقضا.</p>';
    $rules=query('SELECT r.*,COALESCE(p.minimum_gap_days,1) minimum_gap_days FROM sms_reminder_rules r LEFT JOIN sms_reminder_policy p ON p.rule_id=r.id WHERE r.company_id=? ORDER BY r.id DESC LIMIT 100',[$company])->fetchAll();
    array_unshift($rules,['id'=>0,'kind'=>'taxi_license','days_before'=>7,'send_time'=>'09:00:00','template_id'=>0,'line_filter'=>'[]','daily_limit'=>100,'minimum_gap_days'=>1,'enabled'=>0]);
    echo '<div class="sy-reminder-list">';
    foreach($rules as $rule){
        echo '<form method="post" class="form-grid sy-reminder-rule">'.csrf_field().'<input type="hidden" name="action" value="save_reminder"><input type="hidden" name="rule_id" value="'.(int)$rule['id'].'"><h3 class="wide">'.($rule['id']?'قانون '.e(fa_digits($rule['id'])):'قانون جدید').'</h3><label>نوع مدرک<select name="kind">';
        foreach(REGISTRY_REFERENCE_LABELS as $key=>$label)if($key!=='vehicles')echo '<option value="'.e($key).'" '.($key===$rule['kind']?'selected':'').'>'.e($label).'</option>';
        echo '</select></label><label>روز نسبت به انقضا<input name="days_before" inputmode="numeric" required value="'.e(fa_digits($rule['days_before'])).'"></label><label>ساعت تهران<input type="time" step="60" name="send_time" required dir="ltr" value="'.e(substr($rule['send_time'],0,5)).'"></label><label>سقف روزانه (۱ تا ۵۰۰)<input name="daily_limit" inputmode="numeric" required value="'.e(fa_digits($rule['daily_limit'])).'"></label><label>فاصله بین پیامک‌های همین نوع مدرک (روز)<input name="minimum_gap_days" inputmode="numeric" required value="'.e(fa_digits($rule['minimum_gap_days'])).'"></label><label>قالب<select name="template_id" required><option value="">انتخاب کنید</option>';
        foreach($templates as $t)echo '<option value="'.(int)$t['id'].'" '.((int)$t['id']===(int)$rule['template_id']?'selected':'').'>'.e($t['title']).'</option>';
        echo '</select></label><label class="wide">خطوط مجاز (اختیاری؛ خالی یعنی همه خطوط مجاز)<select multiple size="5" name="lines[]" aria-describedby="sms-reminder-lines-help">';
        $chosen=json_decode($rule['line_filter'],true)?:[];
        sms_render_line_options($lines,$chosen);
        echo '</select><small id="sms-reminder-lines-help">برای چندانتخابی در رایانه Ctrl یا Command را نگه دارید؛ در موبایل گزینه‌ها را جداگانه انتخاب کنید. پس از تغییر دسترسی خطوط، قانون باید دوباره تأیید و فعال شود.</small></label><fieldset class="sy-reminder-activation wide"><legend>کنترل فعال‌سازی</legend><label><input type="checkbox" name="enabled" value="1" data-reminder-enabled '.($rule['enabled']?'checked':'').'> این قانون فعال باشد</label><label><input type="checkbox" name="confirm_enable" value="1" data-reminder-confirm aria-describedby="sms-reminder-confirm-help-'.(int)$rule['id'].'"> ارسال خودکار با حساب پیامک همین شرکت را تأیید می‌کنم</label><small class="sy-reminder-confirmation-note" id="sms-reminder-confirm-help-'.(int)$rule['id'].'" data-reminder-guidance aria-live="polite">برای ذخیره قانون در حالت فعال، هر دو گزینه را تأیید کنید.</small></fieldset><div class="wide sy-reminder-actions"><button>ذخیره قانون</button></div></form>';
        if($rule['id']&&$rule['enabled'])echo '<form method="post">'.csrf_field().'<input type="hidden" name="rule_id" value="'.(int)$rule['id'].'"><button name="action" value="disable_reminder">غیرفعال کردن فوری</button></form>';
    }
    echo '</div></section>';
}


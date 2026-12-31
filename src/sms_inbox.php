<?php
declare(strict_types=1);

/** Existing SMS-center inbox; uses the same pinned provider and encrypted company credentials. */
function sms_inbox_mobile(string $value): string {
    $value=preg_replace('/[\s()+-]/u','',ascii_digits($value))??'';
    if(str_starts_with($value,'0098'))$value='0'.substr($value,4);
    elseif(str_starts_with($value,'98'))$value='0'.substr($value,2);
    if(!preg_match('/^09[0-9]{9}$/D',$value))throw new RuntimeException('فرستنده پیامک معتبر نیست.');
    return $value;
}
function sms_inbox_worker_state(int $tenant,string $state,?int $count=null): void {
    if(!in_array($state,['running','ok','error'],true))throw new LogicException('Invalid inbox worker state');
    $values=['sms_inbox_worker_state'=>$state];
    if($state==='running')$values['sms_inbox_last_poll']=(string)time();
    if($count!==null)$values['sms_inbox_last_count']=(string)$count;
    foreach($values as $key=>$value)query('INSERT INTO app_settings(company_id,setting_key,setting_value) VALUES(?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)',[$tenant,$key,$value]);
}
function sms_inbox_import(int $tenant,array $messages,string $expectedLine): int {
    $line=ascii_digits(trim($expectedLine));
    if(!preg_match('/^[0-9]{3,24}$/D',$line))throw new RuntimeException('خط اختصاصی دریافت شرکت باید مشخص باشد.');
    $count=0;db()->beginTransaction();
    try{
        foreach($messages as $message){
            $id=(string)($message->id??'');$recipient=ascii_digits(trim((string)($message->line??'')));
            if(!preg_match('/^[0-9]{1,19}$/D',$id)||$recipient!==$line)throw new RuntimeException('شناسه یا خط پیام ورودی با تنظیمات شرکت مطابقت ندارد.');
            $sender=sms_inbox_mobile((string)($message->mobile??''));$text=(string)($message->message??'');$date=(string)($message->date??'');
            if(mb_strlen($text)>1600||mb_strlen($date)>50||!preg_match('//u',$text))throw new RuntimeException('پاسخ صندوق ورودی خارج از قرارداد است؛ دریافت را در پنل سرویس‌دهنده بررسی کنید.');
            $q=query('INSERT INTO sms_inbox_messages(company_id,provider_message_id,sender,recipient,message_text,received_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',[$tenant,$id,$sender,$recipient,$text,$date]);
            $count+=$q->rowCount()===1?1:0;
        }
        db()->commit();return $count;
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
}
function appointment_sms_person(int $tenant,int $branch,string $mobile): array {
    $rows=query('SELECT first_name,last_name,national_code,mobile,driver_type FROM appointment_visitors WHERE company_id=? AND branch_id=? AND mobile=? AND national_code IS NOT NULL LIMIT 2',[$tenant,$branch,$mobile])->fetchAll();
    if(!$rows)$rows=query('SELECT first_name,last_name,national_code,mobile,driver_type FROM customers WHERE company_id=? AND mobile=? LIMIT 2',[$tenant,$mobile])->fetchAll();
    if(!$rows)$rows=query("SELECT first_name,last_name,national_code,mobile,'taxi' AS driver_type FROM global_drivers WHERE mobile=? LIMIT 2",[$mobile])->fetchAll();
    // A shared family phone must never choose one person's identity arbitrarily.
    if(count($rows)===1)return $rows[0];
    return ['first_name'=>'مراجعه‌کننده','last_name'=>'','national_code'=>'','mobile'=>$mobile,'driver_type'=>'visitor'];
}
function sms_inbox_process(int $tenant,int $messageId,?int $confirmedBranch=null,?int $confirmedService=null): array {
    $sessionBefore=$_SESSION;
    db()->beginTransaction();
    try{
        $msg=query('SELECT * FROM sms_inbox_messages WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$messageId])->fetch();
        if(!$msg)throw new RuntimeException('پیام ورودی یافت نشد.');
        query('SELECT id FROM companies WHERE id=? AND is_active=1 FOR UPDATE',[$tenant])->fetch();
        if($msg['appointment_id']){db()->commit();return ['duplicate'=>true,'appointment_id'=>(int)$msg['appointment_id']];}
        $code=ascii_digits(trim($msg['message_text']));$reason='';$status='unmatched';$route=null;
        if($confirmedBranch!==null&&$confirmedService!==null){
            $route=query('SELECT * FROM appointment_sms_routes WHERE company_id=? AND branch_id=? AND service_id=? AND is_active=1',[$tenant,$confirmedBranch,$confirmedService])->fetch();
        }elseif(preg_match('/^[0-9]{1,12}$/D',$code))$route=query('SELECT * FROM appointment_sms_routes WHERE company_id=? AND sms_code=? AND is_active=1 FOR UPDATE',[$tenant,$code])->fetch();
        else{$status='invalid';$reason='متن باید فقط عدد خدمت باشد.';}
        if(!$route){
            query('UPDATE sms_inbox_messages SET status=?,status_reason=? WHERE company_id=? AND id=?',[$status,$reason?:'کد خدمت تعریف نشده است؛ شعبه و خدمت را دستی تأیید کنید.',$tenant,$messageId]);db()->commit();return ['status'=>$status];
        }
        $branch=(int)$route['branch_id'];$actor=(int)$route['actor_id'];
        if(!appointment_actor_valid($tenant,$branch,$actor))throw new RuntimeException('کاربر پردازش پیامک، دسترسی فعال به شعبه ندارد.');
        $u=query('SELECT * FROM users WHERE id=? AND company_id=?',[$actor,$tenant])->fetch();
        $_SESSION['user']=$u;$_SESSION['auth_version']=(int)$u['auth_version'];if($u['role']==='superadmin')$_SESSION['selected_company']=$tenant;
        $recent=(int)query("SELECT COUNT(*) FROM sms_inbox_messages WHERE company_id=? AND sender=? AND status='issued' AND imported_at>=DATE_SUB(NOW(),INTERVAL 1 HOUR)",[$tenant,$msg['sender']])->fetchColumn();
        if($recent>=5&&$confirmedBranch===null){query("UPDATE sms_inbox_messages SET status='review',status_reason='بیش از پنج نوبت در ساعت برای یک فرستنده؛ بررسی اپراتور لازم است.' WHERE company_id=? AND id=?",[$tenant,$messageId]);db()->commit();return ['status'=>'review'];}
        $issued=appointment_issue($tenant,$branch,$actor,(int)$route['service_id'],['source'=>'sms','person'=>appointment_sms_person($tenant,$branch,$msg['sender'])]);
        query("UPDATE sms_inbox_messages SET branch_id=?,appointment_id=?,status='issued',status_reason='',processed_at=NOW() WHERE company_id=? AND id=?",[$branch,$issued['id'],$tenant,$messageId]);
        db()->commit();return $issued+['status'=>'issued'];
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
    finally{$_SESSION=$sessionBefore;}
}
function sms_inbox_receive(int $tenant): int {
    require_permission('sms.settings.manage');
    if(config('SMS_INBOX_ENABLED','0')!=='1')throw new RuntimeException('پردازش صندوق ورودی در تنظیمات خصوصی هاست فعال نیست.');
    if(!sms_provider_lock_acquire())throw new RuntimeException('سرویس پیامک مشغول است؛ کمی بعد دوباره تلاش کنید.');
    try{
        $settings=sms_settings_secret($tenant);$line=(string)($settings['expected_line']??'');
        if(!$settings['enabled']||$settings['connection_status']!=='verified'||$line==='')throw new RuntimeException('حساب پیامک و خط اختصاصی شرکت باید تأیید شده باشد.');
        $provider=sms_provider_for($settings['provider']);
        if(!$provider instanceof SodoryarNeginProvider)throw new RuntimeException('قرارداد دریافت این سرویس آماده نیست.');
        sms_inbox_worker_state($tenant,'running');
        $count=sms_inbox_import($tenant,$provider->inbox($settings['credentials']),$line);
        sms_inbox_worker_state($tenant,'ok',$count);return $count;
    }catch(Throwable $e){sms_inbox_worker_state($tenant,'error');throw $e;
    }finally{sms_provider_lock_release();}
}

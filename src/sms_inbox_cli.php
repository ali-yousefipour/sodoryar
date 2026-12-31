<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/localization.php';
require_once __DIR__.'/modules.php';
require_once __DIR__.'/branches.php';
require_once __DIR__.'/sms_settings.php';
require_once __DIR__.'/appointments.php';
if(config('SMS_INBOX_ENABLED','0')!=='1'){fwrite(STDOUT,"SMS inbox disabled.\n");exit(0);}
if(!appointment_ready()||!appointment_intake_ready()){fwrite(STDERR,"Inbox migration 065 required.\n");exit(2);}
if(!sms_provider_lock_acquire()){fwrite(STDOUT,"SMS provider busy.\n");exit(0);}
$failed=false;
try{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $deadline=microtime(true)+45;
    $companies=query("SELECT s.company_id FROM company_sms_settings s JOIN companies c ON c.id=s.company_id AND c.is_active=1 WHERE s.enabled=1 AND s.provider='negin' AND s.connection_status='verified' AND s.expected_line IS NOT NULL AND EXISTS(SELECT 1 FROM appointment_sms_routes r WHERE r.company_id=s.company_id AND r.is_active=1) ORDER BY s.company_id LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
    foreach($companies as $company){
        if(microtime(true)>$deadline)break;$tenant=(int)$company;
        try{
            // Persist a complete received batch before attempting appointment allocation.
            $settings=sms_settings_secret($tenant);$provider=sms_provider_for($settings['provider']);
            if(!$provider instanceof SodoryarNeginProvider)continue;
            sms_inbox_import($tenant,$provider->inbox($settings['credentials']),(string)$settings['expected_line']);
            unset($settings);
            $pending=query("SELECT id FROM sms_inbox_messages WHERE company_id=? AND status='pending' ORDER BY id LIMIT 30",[$tenant])->fetchAll(PDO::FETCH_COLUMN);
            foreach($pending as $id){if(microtime(true)>$deadline)break;sms_inbox_process($tenant,(int)$id);}
        }catch(Throwable){$failed=true;fwrite(STDERR,"SMS inbox requires operator review; no outgoing SMS was sent.\n");}
    }
    // Retain provider IDs for deduplication while removing old processed SMS content.
    query("UPDATE sms_inbox_messages SET sender='',message_text='',received_at='' WHERE status='issued' AND processed_at<DATE_SUB(NOW(),INTERVAL 30 DAY) AND message_text<>'' LIMIT 200");
}finally{sms_provider_lock_release();}
exit($failed?1:0);

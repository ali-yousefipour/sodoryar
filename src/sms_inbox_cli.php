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
if(!appointment_ready()||!appointment_intake_ready()){fwrite(STDERR,"Inbox migration 067 required.\n");exit(2);}
if(!sms_provider_lock_acquire()){fwrite(STDOUT,"SMS provider busy.\n");exit(0);}
$failed=false;
try{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    appointment_sms_poll_once(4);
    // Retain provider IDs for deduplication while removing old processed SMS content.
    query("UPDATE sms_inbox_messages SET sender='',message_text='',received_at='' WHERE status='issued' AND processed_at<DATE_SUB(NOW(),INTERVAL 30 DAY) AND message_text<>'' LIMIT 200");
}finally{sms_provider_lock_release();}
exit($failed?1:0);

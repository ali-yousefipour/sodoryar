<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/localization.php';
require_once __DIR__.'/registry_import.php';
require_once __DIR__.'/registry_reference.php';
require_once __DIR__.'/sms_documents.php';
require_once __DIR__.'/sms_settings.php';
require_once __DIR__.'/sms_center.php';
require_once __DIR__.'/sms_reminders.php';
if(config('SMS_REMINDER_WORKER_ENABLED','0')!=='1'||config('SMS_WORKER_ENABLED','0')!=='1'){fwrite(STDOUT,"Automatic reminders disabled.\n");exit(0);}
if(!sms_queue_ready()||!registry_reference_ready()||!sms_reminders_ready()){fwrite(STDERR,"Required migrations are missing.\n");exit(2);}
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
$now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran'));
$errors=0;$deadline=microtime(true)+45;
foreach(query('SELECT id FROM sms_reminder_rules WHERE enabled=1 AND send_time<=? ORDER BY updated_at,id LIMIT 200',[$now->format('H:i:s')])->fetchAll(PDO::FETCH_COLUMN) as $id){
    if(microtime(true)>$deadline)break;
    try{sms_reminder_enqueue_rule((int)$id,$now);}catch(Throwable $e){$errors++;fwrite(STDERR,"Reminder rule ".(int)$id." skipped safely.\n");}
}
exit($errors?1:0);

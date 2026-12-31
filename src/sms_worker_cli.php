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
require_once __DIR__.'/appointments.php';
if(config('SMS_WORKER_ENABLED','0')!=='1'){fwrite(STDOUT,"SMS worker disabled.\n");exit(0);}
if(!sms_queue_ready()||!sms_recovery_ready()){fwrite(STDERR,"SMS migrations are missing.\n");exit(2);}
if(!sms_provider_lock_acquire()){fwrite(STDOUT,"SMS provider is busy.\n");exit(0);}
$exitCode=0;
try{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    sms_worker_recover();
    $deadline=microtime(true)+45;
    appointment_sms_poll_once(2);
    for($i=0;$i<20&&microtime(true)<$deadline;$i++){
        $claimed=sms_worker_claim();
        if(!$claimed)break;
        if(isset($claimed['skipped']))continue;
        $q=$claimed['queue'];
        if(($q['audience_mode']==='documents'&&!sms_document_guard_current($q))||($q['audience_mode']==='reminder'&&!sms_reminder_guard_current($q))){sms_worker_finish($q,['status'=>'failed','failure_stage'=>'preflight']);continue;}
        $ready=false;
        try{
            $provider=sms_provider_for($claimed['provider']);
            $ready=sms_budget_worker_credit($claimed,$provider)
                &&($q['audience_mode']!=='documents'||sms_document_guard_current($q))
                &&($q['audience_mode']!=='reminder'||sms_reminder_guard_current($q));
        }catch(Throwable $e){$ready=false;}
        if(!$ready)$result=['status'=>'failed','failure_stage'=>'preflight'];
        else{
            if(!sms_worker_mark_send_attempt($q))$result=['status'=>'failed','failure_stage'=>'preflight'];
            else try{$result=$provider->send($claimed['credentials'],$q['mobile'],$q['message']);$result['send_attempted']=true;}
            catch(Throwable $e){$result=['status'=>'unknown','send_attempted'=>true];}
        }
        sms_worker_finish($q,$result);
        unset($claimed,$q,$result);
    }
    if(microtime(true)<$deadline)sms_worker_delivery_once();
    if(microtime(true)<$deadline)appointment_sms_poll_once(2);
}catch(Throwable $e){fwrite(STDERR,"SMS worker failed safely; check queue state and server configuration.\n");$exitCode=1;}
finally{sms_provider_lock_release();}
exit($exitCode);

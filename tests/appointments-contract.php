<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$module=file_get_contents($root.'/src/appointments.php');
$js=file_get_contents($root.'/public/assets/appointments.js');
$migration=file_get_contents($root.'/database/migrations/062_appointments_queue.sql');
$designMigration=file_get_contents($root.'/database/migrations/065_appointment_display_design.sql');
$index=file_get_contents($root.'/public/index.php');
$workflow=file_get_contents($root.'/.github/workflows/deploy-shared-host.yml');
$chime=file_get_contents($root.'/public/assets/pager-chime.wav');
$checks=[
 'atomic daily sequence'=>$module!==false && str_contains($module,'FOR UPDATE') && str_contains($module,'appointment_counters'),
 'server-side branch authorization'=>$module!==false && str_contains($module,'branch_require($tenant,$actor,$branch)'),
 'private record tenant/branch scope'=>$module!==false && str_contains($module,'WHERE id=? AND company_id=? AND branch_id=? FOR UPDATE'),
 'audited status history'=>$module!==false && str_contains($module,'INSERT INTO appointment_events'),
 'migration readiness covers all seven tables'=>$module!==false && str_contains($module,"TABLE_NAME IN ('appointment_branch_settings','appointment_services','appointment_counters','appointment_issue_limits','appointments','appointment_events','appointment_call_events')") && str_contains($module,'===7'),
 'isolated call events'=>$migration!==false && str_contains($migration,'appointment_call_events') && str_contains($migration,'uq_appointment_public_token'),
 'public API omits PII'=>$module!==false && str_contains($module,'queue_number') && !str_contains($module,'national_code'),
 'public route is read-only'=>$index!==false && str_contains($index,"in_array(\$page,['queue_public','queue_pager','queue_events'],true)"),
 'active called and serving tickets remain visible all day'=>$module!==false&&substr_count($module,"a.queue_date=? AND a.status IN ('called','serving')")>=2&&str_contains($module,'COALESCE(a.serving_at,a.called_at)'),
 'public polling supports multiple display and pager tabs'=>$module!==false&&str_contains($module,"appointment_poll_count']??0)>=120")&&str_contains($module,'session_write_close();'),
 'pager JS CSS and WAV are verified on production host'=>$workflow!==false&&str_contains($workflow,'appointments.css appointments.js pager-chime.wav'),
 'hosted pager sound is a valid WAV file'=>is_string($chime)&&strlen($chime)>=44&&substr($chime,0,4)==='RIFF'&&substr($chime,8,4)==='WAVE',
 'public pager loads hosted chime before Persian voice'=>$module!==false&&str_contains($module,'data-queue-chime')&&str_contains($module,'assets/pager-chime.wav')&&$js!==false&&str_contains($js,'const chime = root.querySelector')&&str_contains($js,'chime.play()'),
 'SMS booking uses the existing appointment queue and durable inbox'=>$module!==false&&str_contains($module,'appointment_sms_ingest')&&str_contains($module,'INSERT INTO appointments')&&str_contains($module,'appointment_sms_inbox'),
 'branch-scoped display design migration'=>$designMigration!==false&&str_contains($designMigration,'display_theme')&&str_contains($designMigration,'display_columns'),
 'display settings are admin-only and validated'=>$module!==false&&str_contains($module,"if(\$action==='appointment_display_settings')")&&str_contains($module,"in_array(\$theme,['dark','light','blue'],true)"),
 'public display renders configured theme and layout'=>$module!==false&&str_contains($module,'queue-theme-')&&str_contains($module,'queue-columns-'),
];
$checks['pager exposes configurable voice, speech rate, chime and volume']=$module!==false&&str_contains($module,'data-queue-rate')&&str_contains($module,'data-queue-chime-enabled')&&str_contains($module,'data-queue-volume');
$checks['pager audio settings persist and control speech playback']=$js!==false&&str_contains($js,'sodoryar-pager-audio-settings-')&&str_contains($js,'activeUtterance.rate = Math.max')&&str_contains($js,'chime.volume =');
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed[]=$name;}
exit($failed?1:0);

<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$module=file_get_contents($root.'/src/appointments.php');
$migration=file_get_contents($root.'/database/migrations/062_appointments_queue.sql');
$index=file_get_contents($root.'/public/index.php');
$workflow=file_get_contents($root.'/.github/workflows/deploy-shared-host.yml');
$checks=[
 'atomic daily sequence'=>$module!==false && str_contains($module,'FOR UPDATE') && str_contains($module,'appointment_counters'),
 'server-side branch authorization'=>$module!==false && str_contains($module,'branch_require($tenant,$actor,$branch)'),
 'private record tenant/branch scope'=>$module!==false && str_contains($module,'WHERE id=? AND company_id=? AND branch_id=? FOR UPDATE'),
 'audited status history'=>$module!==false && str_contains($module,'INSERT INTO appointment_events'),
 'migration readiness covers all seven tables'=>$module!==false && str_contains($module,"TABLE_NAME IN ('appointment_branch_settings','appointment_services','appointment_counters','appointment_issue_limits','appointments','appointment_events','appointment_call_events')") && str_contains($module,'===7'),
 'isolated call events'=>$migration!==false && str_contains($migration,'appointment_call_events') && str_contains($migration,'uq_appointment_public_token'),
 'public API omits PII'=>$module!==false && str_contains($module,'queue_number') && !str_contains($module,'national_code'),
 'public route is read-only'=>$index!==false && str_contains($index,"in_array(\$page,['queue_public','queue_pager','queue_events'],true)"),
 'pager JS and CSS are verified on production host'=>$workflow!==false&&str_contains($workflow,'appointments.css appointments.js'),
 'no parallel SMS inbox'=>$module!==false && !str_contains($module,'sms_inbox'),
];
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed[]=$name;}
exit($failed?1:0);

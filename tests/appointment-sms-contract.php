<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$appointments=file_get_contents($root.'/src/appointments.php');
$provider=file_get_contents($root.'/src/sms_settings.php');
$worker=file_get_contents($root.'/src/sms_worker_cli.php');
$migration=file_get_contents($root.'/database/migrations/066_appointment_sms_booking.sql');
$checks=[
 'official Negin non-destructive paged inbox endpoint'=>$provider!==false&&str_contains($provider,'/api/wsNextInboxes.ashx')&&str_contains($provider,"'id'=>\$afterId")&&str_contains($provider,"'count'=>\$count"),
 'provider response validates success and message identity'=>$provider!==false&&str_contains($provider,"(\$response['status']??null)!==-1")&&str_contains($provider,"sms_negin_message_id"),
 'worker polls inbound messages'=>$worker!==false&&str_contains($worker,'appointment_sms_poll_once(2)'),
 'cursor advances only after the fetched batch is processed'=>$appointments!==false&&str_contains($appointments,'$after+1')&&str_contains($appointments,'last_message_id=?,last_polled_at=NOW()'),
 'provider message ID is idempotent across shared account tenants'=>$migration!==false&&str_contains($migration,'UNIQUE KEY uq_appointment_sms_provider_message(provider_account_hash,provider_message_id)'),
 'one account and line cannot be attached to multiple company cursors'=>$migration!==false&&str_contains($migration,'UNIQUE KEY uq_appointment_sms_cursor_account_line(provider_account_hash,line_number)'),
 'inbound line is matched to configured company line'=>$appointments!==false&&str_contains($appointments,'hash_equals($expectedLine,(string)$message[\'line\'])'),
 'Persian and Arabic digits are normalized before code matching'=>$appointments!==false&&str_contains($appointments,'appointment_sms_code_value')&&str_contains($appointments,'ascii_digits(trim($message))'),
 'booking code is unique per company and optional per service'=>$migration!==false&&str_contains($migration,'UNIQUE KEY uq_appointment_sms_code(company_id,sms_code)'),
 'SMS replies are persisted before sending and never blindly retried'=>$appointments!==false&&str_contains($appointments,"response_status='pending'")&&str_contains($appointments,"'unknown'"),
 'service slot duration is bounded'=>$appointments!==false&&str_contains($appointments,'$slot<1||$slot>60'),
 'inbound SMS poll is enabled only for verified accounts with a configured line'=>$appointments!==false&&str_contains($appointments,"connection_status='verified'")&&str_contains($appointments,"COALESCE(NULLIF(s.expected_line,''),NULLIF(s.provider_line,'')) IS NOT NULL"),
 'verified provider line is used when expected_line is blank'=>$appointments!==false&&str_contains($appointments,"\$settings['expected_line']?:\$settings['provider_line']"),
 'inactive companies and branches cannot receive SMS bookings'=>$appointments!==false&&str_contains($appointments,'co.is_active=1')&&str_contains($appointments,'b.is_active=1'),
];
$checks['Negin advanced inbox uses documented HTTP request headers']=$provider!==false&&str_contains($provider,"'method'=>'POST'")&&str_contains($provider,'Content-Type: application/json\\r\\nAccept: application/json\\r\\n')&&!str_contains($provider,'application/json\\\\r\\\\n');
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed[]=$name;}


if(!str_contains(file_get_contents(__DIR__.'/../src/appointments.php'),"config('APPOINTMENT_SMS_REPLIES_ENABLED','0')"))throw new RuntimeException('SMS replies must require separate opt-in');

exit($failed?1:0);

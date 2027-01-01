<?php
declare(strict_types=1);
// This prerequisite refuses any database except the disposable localhost test schema.
define('SODORYAR_TEST_PRE065',true);
require __DIR__.'/mysql-tenant-smoke.php';
require $root.'/src/branches.php';
require $root.'/src/expenses.php';
require $root.'/src/expense_workflow.php';
require $root.'/src/expense_settlement.php';
require $root.'/src/expense_returns.php';
require $root.'/src/expenses_page.php';
require $root.'/src/expense_financial_forms.php';
require $root.'/src/expense_reports.php';
require $root.'/src/expense_report_center.php';
require $root.'/src/expense_pdf.php';
require $root.'/src/appointments.php';
foreach(range(1,2) as $pass)foreach(range(23,29) as $version){
    $files=glob($root.'/database/migrations/'.sprintf('%03d',$version).'_*.sql');
    integration_assert(count($files)===1,'Missing or ambiguous expense migration '.$version);
    apply_sql_fixture($files[0]);
}
$appointmentMigration=glob($root.'/database/migrations/062_appointments_queue.sql');
integration_assert(count($appointmentMigration)===1,'Missing or ambiguous appointment queue migration 062');
apply_sql_fixture($appointmentMigration[0]);
apply_sql_fixture($appointmentMigration[0]);
$displayMigration=glob($root.'/database/migrations/065_appointment_display_design.sql');
integration_assert(count($displayMigration)===1,'Missing appointment display design migration 067');
apply_sql_fixture($displayMigration[0]);
$smsAppointmentMigration=glob($root.'/database/migrations/066_appointment_sms_booking.sql');
integration_assert(count($smsAppointmentMigration)===1,'Missing appointment SMS booking migration 066');
apply_sql_fixture($smsAppointmentMigration[0]);
integration_assert(appointment_ready()&&appointment_branch_ready()&&appointment_display_ready()&&appointment_sms_ready(),'Appointment schema readiness check failed');
apply_sql_fixture($root.'/database/migrations/067_appointment_intake.sql');
apply_sql_fixture($root.'/database/migrations/068_appointment_public_names.sql');
apply_sql_fixture($root.'/database/migrations/067_appointment_intake.sql');

integration_assert(expenses_ready()&&expense_extensions_ready()&&expense_returns_ready(),'Expense schema not ready');
integration_assert(count(array_filter(sodoryar_finance_schema_checks(),static fn($check)=>$check['installed']))===14,'Finance health did not detect all migrated expense stages');
query("UPDATE users SET role='company_admin' WHERE company_id=? AND id=?",[$companyA,$userA]);
$_SESSION['user']=['id'=>$userA,'company_id'=>$companyA,'full_name'=>'CI expense manager','role'=>'company_admin'];
$branch=(int)query('SELECT id FROM branches WHERE company_id=? AND is_default=1',[$companyA])->fetchColumn();
query('INSERT INTO appointment_branch_settings(company_id,branch_id,public_token) VALUES(?,?,?)',[$companyA,$branch,str_repeat('a',64)]);
$displayCfg=query('SELECT display_theme,display_columns FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$companyA,$branch])->fetch();
query("UPDATE appointment_branch_settings SET display_theme='blue',display_columns=2,display_title='CI queue' WHERE company_id=? AND branch_id=?",[$companyA,$branch]);
$displayCfg=query('SELECT display_theme,display_columns,display_title FROM appointment_branch_settings WHERE company_id=? AND branch_id=?',[$companyA,$branch])->fetch();
integration_assert($displayCfg&&$displayCfg['display_theme']==='blue'&&(int)$displayCfg['display_columns']===2&&$displayCfg['display_title']==='CI queue','Branch display design settings were not persisted');
$smsQueueService=insert_fixture('INSERT INTO appointment_services(company_id,branch_id,title,queue_code,sms_code,sms_enabled,slot_minutes,created_by) VALUES(?,?,?,?,?,1,7,?)',[$companyA,$branch,'CI SMS queue','SMS','4821',$userA]);
$smsMessage=['id'=>900001,'mobile'=>'989123456789','line'=>'9830003300','date'=>date('Y-m-d H:i'),'message'=>'۴۸۲۱'];
integration_assert(appointment_sms_ingest($companyA,hash('sha256','ci-sms-account'),'9830003300',$smsMessage),'Valid Persian-digit SMS did not create a queue ticket');
$smsTicket=query("SELECT a.id,a.queue_number,i.response_text,i.response_status,i.processing_status FROM appointments a JOIN appointment_sms_inbox i ON i.appointment_id=a.id AND i.company_id=a.company_id WHERE a.company_id=? AND a.service_id=? AND i.provider_message_id=?",[$companyA,$smsQueueService,900001])->fetch();
integration_assert($smsTicket&&$smsTicket['processing_status']==='booked'&&$smsTicket['response_status']==='pending'&&str_contains($smsTicket['response_text'],$smsTicket['queue_number']),'SMS queue ticket or reply payload was not persisted');
$beforeSmsDuplicate=(int)query('SELECT COUNT(*) FROM appointments WHERE company_id=? AND service_id=?',[$companyA,$smsQueueService])->fetchColumn();
integration_assert(!appointment_sms_ingest($companyA,hash('sha256','ci-sms-account'),'9830003300',$smsMessage)&&(int)query('SELECT COUNT(*) FROM appointments WHERE company_id=? AND service_id=?',[$companyA,$smsQueueService])->fetchColumn()===$beforeSmsDuplicate,'Duplicate provider message created a second appointment');
$invalidMessage=$smsMessage;$invalidMessage['id']=900002;$invalidMessage['message']='9999';
integration_assert(appointment_sms_ingest($companyA,hash('sha256','ci-sms-account'),'9830003300',$invalidMessage),'Invalid code message was not recorded');
integration_assert(query("SELECT processing_status FROM appointment_sms_inbox WHERE company_id=? AND provider_message_id=900002",[$companyA])->fetchColumn()==='invalid_code','Invalid SMS code was not rejected');
$wrongLine=$smsMessage;$wrongLine['id']=900003;$wrongLine['line']='9830003301';
integration_assert(!appointment_sms_ingest($companyA,hash('sha256','ci-sms-account'),'9830003300',$wrongLine),'SMS from another receiving line crossed tenant line scope');
integration_assert(!appointment_sms_ingest($companyB,hash('sha256','ci-sms-account'),'9830003300',$smsMessage),'Shared provider message was accepted by a second tenant');

$queueService=insert_fixture('INSERT INTO appointment_services(company_id,branch_id,title,queue_code,created_by) VALUES(?,?,?,?,?)',[$companyA,$branch,'CI queue service','CI',$userA]);
$queueFirst=appointment_issue($companyA,$branch,$userA,$queueService);
$queueSecond=appointment_issue($companyA,$branch,$userA,$queueService);
integration_assert($queueFirst['number']!==$queueSecond['number'],'Daily queue number was duplicated');
$beforeRateLimit=(int)query('SELECT COUNT(*) FROM appointments WHERE company_id=? AND branch_id=?',[$companyA,$branch])->fetchColumn();
query('UPDATE appointment_issue_limits SET request_count=30 WHERE company_id=? AND branch_id=? AND actor_id=?',[$companyA,$branch,$userA]);
$rateLimitBlocked=false;try{appointment_issue($companyA,$branch,$userA,$queueService);}catch(RuntimeException){$rateLimitBlocked=true;}
integration_assert($rateLimitBlocked&&(int)query('SELECT COUNT(*) FROM appointments WHERE company_id=? AND branch_id=?',[$companyA,$branch])->fetchColumn()===$beforeRateLimit,'Appointment issue rate limit did not block the 31st request');
appointment_transition($companyA,$branch,$userA,$queueFirst['id'],'call','1');
$duplicateCallBlocked=false;try{appointment_transition($companyA,$branch,$userA,$queueFirst['id'],'call','2');}catch(RuntimeException){$duplicateCallBlocked=true;}
integration_assert($duplicateCallBlocked,'A called appointment was assigned to a second booth');
appointment_transition($companyA,$branch,$userA,$queueFirst['id'],'start','1');
appointment_transition($companyA,$branch,$userA,$queueFirst['id'],'complete','1');
appointment_transition($companyA,$branch,$userA,$queueSecond['id'],'call','2');
appointment_transition($companyA,$branch,$userA,$queueSecond['id'],'noshow','2','CI no-show');
integration_assert((int)query('SELECT COUNT(*) FROM appointment_events e JOIN appointments a ON a.id=e.appointment_id AND a.company_id=e.company_id AND a.branch_id=e.branch_id WHERE e.company_id=? AND e.branch_id=? AND a.service_id=?',[$companyA,$branch,$queueService])->fetchColumn()===7,'Appointment status history incomplete');
integration_assert((int)query('SELECT COUNT(*) FROM appointment_events e JOIN appointments a ON a.id=e.appointment_id WHERE e.company_id=? AND e.branch_id=? AND a.service_id=? AND e.reason=\'رزرو پیامکی\'',[$companyA,$branch,$smsQueueService])->fetchColumn()===1,'SMS appointment audit event missing');
$foreignBranch=(int)query('SELECT id FROM branches WHERE company_id=? AND is_default=1',[$companyB])->fetchColumn();
$foreignQueueBlocked=false;try{appointment_issue($companyA,$foreignBranch,$userA,$queueService);}catch(RuntimeException){$foreignQueueBlocked=true;}
integration_assert($foreignQueueBlocked,'Cross-company queue issue was accepted');

integration_assert((int)(appointment_public_branch(str_repeat('a',64))['branch_id']??0)===$branch,'Public queue token resolved to the wrong branch');
integration_assert(appointment_pager_claim($companyA,$branch,hash('sha256','ci-pager-one')),'First pager device was not claimed');
integration_assert(!appointment_pager_claim($companyA,$branch,hash('sha256','ci-pager-two')),'A second pager device took the active branch lease');
integration_assert(appointment_pager_claim($companyA,$branch,hash('sha256','ci-pager-one')),'Active pager heartbeat was rejected');
query('UPDATE appointment_issue_limits SET request_count=0 WHERE company_id=? AND branch_id=? AND actor_id=?',[$companyA,$branch,$userA]);
$queueThird=appointment_command($companyA,$branch,$userA,['operation'=>'issue','service_id'=>$queueService,'request_key'=>str_repeat('c',32),'person_mode'=>'anonymous']);
$queueThirdRetry=appointment_command($companyA,$branch,$userA,['operation'=>'issue','service_id'=>$queueService,'request_key'=>str_repeat('c',32),'person_mode'=>'anonymous']);
integration_assert($queueThird['id']===$queueThirdRetry['id']&&!empty($queueThirdRetry['duplicate']),'Repeated issue request created another appointment');
query('INSERT INTO appointment_sms_routes(company_id,branch_id,service_id,sms_code,actor_id) VALUES(?,?,?,?,?)',[$companyA,$branch,$queueService,'15',$userA]);
$smsFixture=(object)['id'=>'650001','mobile'=>'989120000123','line'=>'300065','message'=>'۱۵','date'=>'CI synthetic'];
integration_assert(sms_inbox_import($companyA,[$smsFixture],'300065')===1,'Synthetic SMS not imported');
integration_assert(sms_inbox_import($companyA,[$smsFixture],'300065')===0,'SMS retry was not deduplicated');
$smsFixtureId=(int)query('SELECT id FROM sms_inbox_messages WHERE company_id=? AND provider_message_id=?',[$companyA,'650001'])->fetchColumn();
$smsIssued=sms_inbox_process($companyA,$smsFixtureId);$smsRetried=sms_inbox_process($companyA,$smsFixtureId);
integration_assert(($smsIssued['status']??'')==='issued'&&($smsRetried['appointment_id']??0)===$smsIssued['id'],'SMS issue/retry was not atomic and idempotent');
integration_assert((int)query("SELECT COUNT(*) FROM appointments WHERE company_id=? AND id=? AND source='sms' AND visitor_id IS NOT NULL",[$companyA,$smsIssued['id']])->fetchColumn()===1,'SMS did not attach private visitor data');
$smsInvalid=clone $smsFixture;$smsInvalid->id='650002';$smsInvalid->message='invalid';sms_inbox_import($companyA,[$smsInvalid],'300065');
$invalidId=(int)query('SELECT id FROM sms_inbox_messages WHERE company_id=? AND provider_message_id=?',[$companyA,'650002'])->fetchColumn();
integration_assert((sms_inbox_process($companyA,$invalidId)['status']??'')==='invalid','Malformed SMS created an appointment');
$crossInbox=false;try{sms_inbox_process($companyB,$smsFixtureId);}catch(RuntimeException){$crossInbox=true;}
integration_assert($crossInbox,'Cross-company inbox processing was accepted');
$reviewId=0;
foreach(range(100,104) as $suffix){$reviewMessage=clone $smsFixture;$reviewMessage->id='650'.$suffix;sms_inbox_import($companyA,[$reviewMessage],'300065');$reviewId=(int)query('SELECT id FROM sms_inbox_messages WHERE company_id=? AND provider_message_id=?',[$companyA,$reviewMessage->id])->fetchColumn();$reviewResult=sms_inbox_process($companyA,$reviewId);}
integration_assert(($reviewResult['status']??'')==='review','Excess sender requests were not held for review');
integration_assert((sms_inbox_process($companyA,$reviewId,$branch,$queueService)['status']??'')==='issued','Authorized manual confirmation could not resolve a held SMS');
$otherQueueService=insert_fixture('INSERT INTO appointment_services(company_id,branch_id,title,queue_code,created_by) VALUES(?,?,?,?,?)',[$companyA,$branch,'CI second queue service','CI2',$userA]);
$otherQueue=appointment_issue($companyA,$branch,$userA,$otherQueueService);
integration_assert((int)substr($otherQueue['number'],strrpos($otherQueue['number'],'-')+1)>(int)substr($smsIssued['number'],strrpos($smsIssued['number'],'-')+1),'Two branch services received the same audible sequence');
$queueReport=appointment_report_data($companyA,$branch,['date_from'=>date('Y-m-01'),'date_to'=>date('Y-m-d')]);
integration_assert(count($queueReport['rows'])>=5,'Appointment report lost branch rows');
$queueProcesses=[];
foreach(range(0,5) as $i){
    $pipes=[];$process=proc_open([PHP_BINARY,__DIR__.'/appointment-concurrent-worker.php','issue',(string)$companyA,(string)$branch,(string)$userA,(string)($i%2?$queueService:$otherQueueService)],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    integration_assert(is_resource($process),'Could not start isolated appointment concurrency worker');$queueProcesses[]=[$process,$pipes];
}
$parallelNumbers=[];
foreach($queueProcesses as [$process,$pipes]){
    $result=json_decode(stream_get_contents($pipes[1]),true);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    integration_assert($exit===0&&$stderr===''&&($result['ok']??false),'Concurrent appointment issue failed: '.json_encode(['exit'=>$exit,'result'=>$result],JSON_THROW_ON_ERROR));$parallelNumbers[]=(int)substr($result['number'],strrpos($result['number'],'-')+1);
}
integration_assert(count(array_unique($parallelNumbers))===6,'Simultaneous services received duplicate audible numbers');
$queueProcesses=[];
foreach(range(1,2) as $i){$pipes=[];$process=proc_open([PHP_BINARY,__DIR__.'/appointment-concurrent-worker.php','call',(string)$companyA,(string)$branch,(string)$userA,(string)$queueThird['id']],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$queueProcesses[]=[$process,$pipes];}
$successfulCalls=0;
foreach($queueProcesses as [$process,$pipes]){$result=json_decode(stream_get_contents($pipes[1]),true);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);integration_assert($exit===0&&$stderr==='','Concurrent call worker failed');$successfulCalls+=!empty($result['ok'])?1:0;}
integration_assert($successfulCalls===1,'One waiting appointment was assigned by simultaneous operators more than once');
$category=(int)query("SELECT id FROM expense_categories WHERE company_id=? AND classification='expense' LIMIT 1",[$companyA])->fetchColumn();
$register=insert_fixture('INSERT INTO cash_registers(company_id,branch_id,name) VALUES(?,?,?)',[$companyA,$branch,'CI expenses isolated']);
$shift=insert_fixture("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at) VALUES(?,?,?,?,NOW())",[$companyA,$register,$userA,2000000]);
$salesBefore=(string)query('SELECT SUM(total_amount) FROM invoices WHERE company_id=?',[$companyA])->fetchColumn();
function expense_expect_blocked(callable $action,string $message): void {
    try{$action();}catch(RuntimeException $ex){return;}
    throw new RuntimeException($message);
}
function expense_test_balance(int $tenant,int $shift): int {
    return cashbox_expected_cash($tenant,$shift);
}
function expense_test_input(int $branch,int $category,string $method,?int $source,int $amount): array {
    return ['branch_id'=>$branch,'category_id'=>$category,'expense_date'=>jalali_datetime(date('Y-m-d'),true),'title'=>'خرید چای آزمایشی','notes'=>'isolated fixture','request_key'=>bin2hex(random_bytes(32)),
        'items'=>[['title'=>'چای','quantity'=>'۱','unit'=>'عدد','price'=>(string)$amount]],
        'payments'=>[['method'=>$method,'amount'=>(string)$amount,'source'=>$source,'tracking'=>'CI']]];
}
$input=expense_test_input($branch,$category,'cash',$shift,500000);
$expense=expense_create($input);
integration_assert(expense_create($input)===$expense,'Create retry duplicated document');
integration_assert(expense_test_balance($companyA,$shift)===2000000,'Pending expense posted cash');
expense_review($expense,'approved','CI approved');
integration_assert(expense_test_balance($companyA,$shift)===1500000,'2,000,000 minus 500,000 cash reconciliation failed');
expense_expect_blocked(fn()=>expense_review($expense,'approved','CI repeated'),'Repeated approval accepted');
expense_expect_blocked(fn()=>expense_void($expense,'CI administrative void'),'Administrative void fabricated a cash refund');
$payment=(int)query('SELECT id FROM expense_payments WHERE company_id=? AND expense_id=?',[$companyA,$expense])->fetchColumn();
$refund=['kind'=>'payment','target'=>$payment,'amount'=>'200000','cash_shift_id'=>$shift,'reference'=>'CI refund receipt','reason'=>'CI actual refund received','refund_confirmed'=>'1','request_key'=>bin2hex(random_bytes(32))];
expense_expect_blocked(fn()=>expense_return($expense,array_replace($refund,['refund_confirmed'=>'0'])),'Unconfirmed refund accepted');
expense_return($expense,$refund);expense_return($expense,$refund);
integration_assert(expense_test_balance($companyA,$shift)===1700000,'Partial refund or retry posted incorrectly');
expense_expect_blocked(fn()=>expense_return($expense,array_replace($refund,['request_key'=>bin2hex(random_bytes(32))])),'Same receipt with new request key accepted');
expense_expect_blocked(fn()=>expense_return($expense,array_replace($refund,['amount'=>'1'])),'Changed retry accepted');
expense_expect_blocked(fn()=>expense_return($expense,array_replace($refund,['request_key'=>bin2hex(random_bytes(32)),'amount'=>'300001'])),'Excess refund accepted');
// The original closed shift is immutable; actual receipts enter a new open shift.
query("UPDATE cash_shifts SET status='approved',closed_at=NOW() WHERE company_id=? AND id=?",[$companyA,$shift]);
$nextShift=insert_fixture("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at) VALUES(?,?,?,?,NOW())",[$companyA,$register,$userA,0]);
expense_return($expense,array_replace($refund,['amount'=>'300000','cash_shift_id'=>$nextShift,'reference'=>'CI second cash receipt','request_key'=>bin2hex(random_bytes(32))]));
integration_assert(expense_test_balance($companyA,$nextShift)===300000,'Closed-shift refund did not reach new owned shift');
$inflows=(string)query("SELECT SUM(amount) FROM cash_shift_adjustments WHERE company_id=? AND direction='in'",[$companyA])->fetchColumn();
expense_void($expense,'CI all payments returned');
integration_assert((string)query("SELECT SUM(amount) FROM cash_shift_adjustments WHERE company_id=? AND direction='in'",[$companyA])->fetchColumn()===$inflows,'Void posted refund twice');
$personal=expense_create(expense_test_input($branch,$category,'personal',null,200000));expense_review($personal,'approved','CI personal');
integration_assert(expense_employee_due($companyA,$personal)===200000,'Personal expense failed to create liability');
$settle=['amount'=>'150000','method'=>'cash','source'=>$nextShift,'payment_confirmed'=>'1','request_key'=>bin2hex(random_bytes(32))];
expense_settle($personal,$settle);expense_settle($personal,$settle);
integration_assert(expense_employee_due($companyA,$personal)===50000,'Partial settlement or retry liability incorrect');
expense_expect_blocked(fn()=>expense_settle($personal,array_replace($settle,['amount'=>'50001','request_key'=>bin2hex(random_bytes(32))])),'Over-settlement accepted');
$settlement=(int)query('SELECT id FROM expense_settlements WHERE company_id=? AND expense_id=?',[$companyA,$personal])->fetchColumn();
$settlementRefund=array_replace($refund,['kind'=>'settlement','target'=>$settlement,'amount'=>'50000','cash_shift_id'=>$nextShift,'request_key'=>bin2hex(random_bytes(32))]);
expense_return($personal,$settlementRefund);expense_return($personal,$settlementRefund);
integration_assert(expense_employee_due($companyA,$personal)===100000,'Partial settlement return did not restore liability exactly once');
expense_expect_blocked(fn()=>expense_void($personal,'CI still settled'),'Outstanding employee settlement could be voided');
expense_return($personal,array_replace($settlementRefund,['amount'=>'100000','reference'=>'CI final settlement receipt','request_key'=>bin2hex(random_bytes(32))]));
integration_assert(expense_employee_due($companyA,$personal)===200000,'Full settlement return liability incorrect');
expense_void($personal,'CI full settlement returned');
$bank=insert_fixture('INSERT INTO banks(name,bank_code) VALUES(?,?)',['CI Bank','CI-EXPENSE']);
$account=insert_fixture('INSERT INTO company_bank_accounts(company_id,branch_id,bank_id,title) VALUES(?,?,?,?)',[$companyA,$branch,$bank,'CI expense account']);
$bankExpense=expense_create(expense_test_input($branch,$category,'bank',$account,100000));expense_review($bankExpense,'approved','CI bank');
$bankPayment=(int)query('SELECT id FROM expense_payments WHERE company_id=? AND expense_id=?',[$companyA,$bankExpense])->fetchColumn();
expense_return($bankExpense,array_replace($refund,['target'=>$bankPayment,'amount'=>'100000','cash_shift_id'=>null,'request_key'=>bin2hex(random_bytes(32))]));
integration_assert((int)query('SELECT account_id FROM expense_returns WHERE company_id=? AND payment_id=?',[$companyA,$bankPayment])->fetchColumn()===$account,'Bank refund lost original account');
expense_void($bankExpense,'CI bank refund received');
$_SESSION['user']['company_id']=$companyB;$_SESSION['user']['id']=$userB;
expense_expect_blocked(fn()=>expense_return($expense,$refund),'Cross-company refund accepted');
$_SESSION['user']=['id'=>$userA,'company_id'=>$companyA,'full_name'=>'CI expense manager','role'=>'company_admin'];
integration_assert((string)query('SELECT SUM(total_amount) FROM invoices WHERE company_id=?',[$companyA])->fetchColumn()===$salesBefore,'Expense operations changed invoice sales');
$draftInput=expense_test_input($branch,$category,'personal',null,100000);
$draftInput=array_replace($draftInput,['mode'=>'draft','extra_amount'=>'20000','discount_amount'=>'5000']);
$draftId=expense_create($draftInput);
integration_assert((string)query('SELECT approval_status FROM expenses WHERE id=?',[$draftId])->fetchColumn()==='draft','Draft was not saved');
integration_assert(!query('SELECT id FROM expense_payments WHERE expense_id=? AND posted_at IS NOT NULL',[$draftId])->fetch(),'Draft posted a payment');
$editInput=array_replace($draftInput,['id'=>$draftId,'version'=>1,'title'=>'CI edited draft','edit_reason'=>'CI draft correction','request_key'=>bin2hex(random_bytes(32))]);
integration_assert(expense_create($editInput)===$draftId&&expense_create($editInput)===$draftId,'Draft edit/retry created another document');
expense_expect_blocked(fn()=>expense_create(array_replace($editInput,['request_key'=>bin2hex(random_bytes(32))])),'Stale draft version accepted');
$submitInput=array_replace($editInput,['mode'=>'submit','version'=>2,'request_key'=>bin2hex(random_bytes(32))]);$submitInput['payments'][0]['amount']='115000';
expense_create($submitInput);expense_review($draftId,'rejected','CI return to author');
$resubmit=array_replace($submitInput,['version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$draftId])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32))]);
expense_create($resubmit);expense_review($draftId,'approved','CI corrected and approved');
expense_expect_blocked(fn()=>expense_create(array_replace($resubmit,['version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$draftId])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32))])),'Approved document was editable without explicit confirmation and reason');
$approvedEdit=array_replace($resubmit,['version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$draftId])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32)),'title'=>'CI approved correction','edit_reason'=>'CI documented correction','correction_confirmed'=>'1']);
$oldPaymentId=(int)query('SELECT id FROM expense_payments WHERE expense_id=?',[$draftId])->fetchColumn();
integration_assert(expense_create($approvedEdit)===$draftId&&expense_create($approvedEdit)===$draftId,'Approved edit duplicated document');
integration_assert((int)query('SELECT id FROM expense_payments WHERE expense_id=?',[$draftId])->fetchColumn()===$oldPaymentId,'Metadata edit reposted payment');
integration_assert((string)query('SELECT title FROM expenses WHERE id=?',[$draftId])->fetchColumn()==='CI approved correction','Approved edit not applied');
integration_assert((int)query("SELECT COUNT(*) FROM activity_logs WHERE company_id=? AND action='expense.revision.before'",[$companyA])->fetchColumn()>0,'Expense edit audit missing');
$savedGet=$_GET;$_GET=['page'=>'expenses','export'=>'print'];
[$printContext,$printTable]=expense_print_payload($companyA);$_GET=$savedGet;
$expectedPrintCost=(string)query("SELECT COALESCE(SUM(total_amount),0) FROM expenses WHERE company_id=? AND approval_status='approved' AND classification='expense'",[$companyA])->fetchColumn();
preg_match('/<tfoot><tr>.*?<\\/tr><\\/tfoot>/s',$printTable,$printFooter);
integration_assert(isset($printFooter[0])&&str_contains($printFooter[0],money($expectedPrintCost)),'Group print footer included non-approved or void expense values');
// Verify pending edits, full amount corrections and cash corrections without duplicate movements.
$pendingInput=expense_test_input($branch,$category,'personal',null,1000);
$pendingId=expense_create($pendingInput);
$pendingEdit=array_replace($pendingInput,['id'=>$pendingId,'version'=>1,'title'=>'CI pending correction','edit_reason'=>'CI pending correction','request_key'=>bin2hex(random_bytes(32))]);
integration_assert(expense_create($pendingEdit)===$pendingId,'Pending correction created a new document');
integration_assert((string)query('SELECT approval_status FROM expenses WHERE id=?',[$pendingId])->fetchColumn()==='pending','Pending correction bypassed review');
expense_void($pendingId,'CI cleanup pending correction');
$amountEdit=array_replace($approvedEdit,['version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$draftId])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32))]);
$amountEdit['items'][0]['price']='120000';$amountEdit['payments'][0]['amount']='135000';
integration_assert(expense_create($amountEdit)===$draftId&&expense_create($amountEdit)===$draftId,'Amount correction duplicated document');
integration_assert(expense_employee_due($companyA,$draftId)===135000,'Personal liability did not follow corrected total');
$globalId=insert_fixture('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(NULL,?,?,?,?)',['ci_global_expense_admin',password_hash('disposable-test-password',PASSWORD_DEFAULT),'CI Global expense admin','superadmin']);
$_SESSION['user']=['id'=>$globalId,'company_id'=>null,'full_name'=>'CI Global expense admin','role'=>'superadmin'];
$_SESSION['selected_company']=$companyA;
$globalDoc=query('SELECT * FROM expenses WHERE company_id=? AND id=?',[$companyA,$draftId])->fetch();
integration_assert(expense_can_edit($globalDoc),'Selected-company superadmin edit action hidden');
$globalEdit=array_replace($amountEdit,['version'=>(int)$globalDoc['version'],'title'=>'CI global admin correction','request_key'=>bin2hex(random_bytes(32))]);
integration_assert(expense_create($globalEdit)===$draftId&&expense_create($globalEdit)===$draftId,'Global admin could not edit existing company expense');
integration_assert((int)query('SELECT created_by FROM expenses WHERE id=?',[$draftId])->fetchColumn()===$userA,'Global correction changed document owner');
integration_assert((int)query("SELECT COUNT(*) FROM expense_events WHERE company_id=? AND expense_id=? AND actor_id=?",[$companyA,$draftId,$globalId])->fetchColumn()===1,'Global correction did not record actual actor');
expense_expect_blocked(fn()=>expense_create(expense_test_input($branch,$category,'personal',null,1000)),'Global admin originated a new expense');
$_SESSION['selected_company']=$companyB;
expense_expect_blocked(fn()=>expense_create(array_replace($globalEdit,['request_key'=>bin2hex(random_bytes(32))])),'Global admin edited expense across selected company');
unset($_SESSION['selected_company']);
$_SESSION['user']=['id'=>$userA,'company_id'=>$companyA,'full_name'=>'CI expense manager','role'=>'company_admin'];
// Partial settlement adjustment preserves the employee's actual historical reimbursement.
$settledInput=expense_test_input($branch,$category,'personal',null,8000);
$settledDoc=expense_create($settledInput);expense_review($settledDoc,'approved','CI original employee expense');
$settledPayment=query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=?',[$companyA,$settledDoc])->fetch();
expense_settle($settledDoc,['amount'=>'3000','method'=>'bank','source'=>$account,'payment_confirmed'=>'1','request_key'=>bin2hex(random_bytes(32))]);
$settledReceipt=query('SELECT * FROM expense_settlements WHERE company_id=? AND expense_id=?',[$companyA,$settledDoc])->fetch();
$settledEdit=array_replace($settledInput,['id'=>$settledDoc,'version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$settledDoc])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32)),'edit_reason'=>'CI documented employee amount correction','correction_confirmed'=>'1']);
$settledEdit['items'][0]['price']='6000';$settledEdit['payments'][0]['amount']='6000';
integration_assert(expense_create($settledEdit)===$settledDoc&&expense_create($settledEdit)===$settledDoc,'Partial settlement correction duplicated expense');
integration_assert(expense_employee_due($companyA,$settledDoc)===3000,'Partial settlement correction did not adjust outstanding balance');
$correctedPersonal=query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=?',[$companyA,$settledDoc])->fetch();
integration_assert($correctedPersonal['id']===$settledPayment['id']&&$correctedPersonal['posted_at']===$settledPayment['posted_at'],'Personal correction replaced historical payment identity');
integration_assert(query('SELECT * FROM expense_settlements WHERE company_id=? AND expense_id=?',[$companyA,$settledDoc])->fetch()===$settledReceipt,'Correction rewrote the settlement receipt');
$excessEdit=array_replace($settledEdit,['version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$settledDoc])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32))]);
$excessEdit['items'][0]['price']='2000';$excessEdit['payments'][0]['amount']='2000';
expense_expect_blocked(fn()=>expense_create($excessEdit),'Correction created an unauthorized employee overpayment');
integration_assert(expense_employee_due($companyA,$settledDoc)===3000,'Rejected overpayment correction changed the employee balance');
expense_return($settledDoc,array_replace($refund,['kind'=>'settlement','target'=>(int)$settledReceipt['id'],'amount'=>'3000','cash_shift_id'=>null,'reference'=>'CI personal correction return','request_key'=>bin2hex(random_bytes(32))]));
expense_void($settledDoc,'CI cleanup corrected employee expense');
$beforeCorrection=expense_test_balance($companyA,$nextShift);
$cashInput=expense_test_input($branch,$category,'cash',$nextShift,1000);
$cashEditId=expense_create($cashInput);expense_review($cashEditId,'approved','CI initial cash expense');
$cashEdit=array_replace($cashInput,['id'=>$cashEditId,'version'=>(int)query('SELECT version FROM expenses WHERE id=?',[$cashEditId])->fetchColumn(),'request_key'=>bin2hex(random_bytes(32)),'edit_reason'=>'CI documented cash recording error','correction_confirmed'=>'1']);
$cashEdit['items'][0]['price']='1200';$cashEdit['payments'][0]['amount']='1200';
integration_assert(expense_create($cashEdit)===$cashEditId&&expense_create($cashEdit)===$cashEditId,'Cash correction duplicated document');
integration_assert(expense_test_balance($companyA,$nextShift)===$beforeCorrection-1200,'Cash correction failed to apply exact net difference');
$cashEditedPayment=(int)query('SELECT id FROM expense_payments WHERE expense_id=?',[$cashEditId])->fetchColumn();
expense_return($cashEditId,array_replace($refund,['target'=>$cashEditedPayment,'amount'=>'1200','cash_shift_id'=>$nextShift,'reference'=>'CI correction returned','request_key'=>bin2hex(random_bytes(32))]));
expense_void($cashEditId,'CI cleanup corrected cash');
integration_assert(expense_test_balance($companyA,$nextShift)===$beforeCorrection,'Corrected cash return changed balance twice');
expense_policy_save($companyA,['approval_mode'=>'none','approval_threshold'=>'0']);
$automatic=expense_create(expense_test_input($branch,$category,'personal',null,20000));
integration_assert((string)query('SELECT approval_status FROM expenses WHERE id=?',[$automatic])->fetchColumn()==='approved','No-approval policy did not finalize');
integration_assert((bool)query('SELECT posted_at FROM expense_payments WHERE expense_id=?',[$automatic])->fetchColumn(),'Automatic approval did not post payment');
expense_policy_save($companyA,['approval_mode'=>'threshold','approval_threshold'=>'100000']);
$atThreshold=expense_create(expense_test_input($branch,$category,'personal',null,100000));
$aboveThreshold=expense_create(expense_test_input($branch,$category,'personal',null,100001));
integration_assert((string)query('SELECT approval_status FROM expenses WHERE id=?',[$atThreshold])->fetchColumn()==='approved','Threshold equality not approved');
integration_assert((string)query('SELECT approval_status FROM expenses WHERE id=?',[$aboveThreshold])->fetchColumn()==='pending','Above-threshold expense bypassed review');
expense_policy_save($companyA,['approval_mode'=>'branch','approval_threshold'=>'0']);
expense_branch_approver_save($companyA,['branch_id'=>$branch,'user_id'=>$otherUserA,'approval_limit'=>'100000']);
$_SESSION['user']=['id'=>$otherUserA,'company_id'=>$companyA,'full_name'=>'CI Branch reviewer','role'=>'operator'];
$small=query('SELECT * FROM expenses WHERE id=?',[$atThreshold])->fetch();$large=query('SELECT * FROM expenses WHERE id=?',[$aboveThreshold])->fetch();
integration_assert(expense_can_review($small)&&!expense_can_review($large),'Branch approver ceiling was not enforced');
integration_assert(!expense_can_review(array_replace($small,['created_by'=>$otherUserA])),'Branch approver can approve own expense');
query('UPDATE user_branch_assignments SET is_active=0 WHERE company_id=? AND user_id=? AND branch_id=?',[$companyA,$otherUserA,$branch]);
integration_assert(!expense_can_review($small),'Revoked branch assignment retained approval');
query('UPDATE user_branch_assignments SET is_active=1 WHERE company_id=? AND user_id=? AND branch_id=?',[$companyA,$otherUserA,$branch]);
$_SESSION['user']=['id'=>$userA,'company_id'=>$companyA,'full_name'=>'CI expense manager','role'=>'company_admin'];
expense_policy_save($companyA,['approval_mode'=>'all','approval_threshold'=>'0']);
integration_assert((string)query('SELECT SUM(total_amount) FROM invoices WHERE company_id=?',[$companyA])->fetchColumn()===$salesBefore,'Workflow operations changed invoice sales');
$expectedCost=(int)query("SELECT COALESCE(SUM(total_amount),0) FROM expenses WHERE company_id=? AND approval_status='approved' AND classification='expense'",[$companyA])->fetchColumn();
$mixedInput=expense_test_input($branch,$category,'personal',null,100000);
$mixedInput['items']=[['title'=>'قلم اول','quantity'=>'۱','unit'=>'عدد','price'=>'40000'],['title'=>'قلم دوم','quantity'=>'۲','unit'=>'عدد','price'=>'30000']];
$mixedInput['payments']=[['method'=>'cash','amount'=>'50000','source'=>$nextShift,'tracking'=>''],['method'=>'bank','amount'=>'25000','source'=>$account,'tracking'=>'CI mixed bank'],['method'=>'personal','amount'=>'25000','source'=>null,'tracking'=>'']];
$balanceBefore=expense_test_balance($companyA,$nextShift);
$mixed=expense_create($mixedInput);expense_review($mixed,'approved','CI mixed approval');
integration_assert(expense_test_balance($companyA,$nextShift)===$balanceBefore-50000&&expense_employee_due($companyA,$mixed)===25000,'Mixed payment allocation changed cash or employee liability incorrectly');
expense_expect_blocked(fn()=>expense_void($mixed,'CI mixed missing receipt'),'Mixed payment void fabricated a receipt');
foreach(query("SELECT id,method,amount FROM expense_payments WHERE company_id=? AND expense_id=? AND method IN ('cash','bank') ORDER BY id",[$companyA,$mixed])->fetchAll() as $mixedPayment){
    expense_return($mixed,['kind'=>'payment','target'=>(int)$mixedPayment['id'],'amount'=>(string)$mixedPayment['amount'],'cash_shift_id'=>$mixedPayment['method']==='cash'?$nextShift:null,'reference'=>'CI mixed receipt '.$mixedPayment['id'],'reason'=>'CI mixed actual return','refund_confirmed'=>'1','request_key'=>bin2hex(random_bytes(32))]);
}
expense_void($mixed,'CI mixed fully returned');
integration_assert(expense_test_balance($companyA,$nextShift)===$balanceBefore,'Mixed payment return and void duplicated or lost cash');
integration_assert((string)query('SELECT SUM(total_amount) FROM invoices WHERE company_id=?',[$companyA])->fetchColumn()===$salesBefore,'Mixed expense changed sales');
echo "PASS: multiple items, cash/bank/personal mixed allocation and cancellation only after actual cash/bank receipts.\n";
foreach(array_keys(expense_report_catalog()) as $reportType){
    $reportFilter=expense_center_filters(['report'=>$reportType]);$reportRows=expense_center_rows($companyA,$reportFilter);
    $reportTotals=expense_center_totals($reportRows,expense_center_columns($reportType));
    if(in_array($reportType,['daily','monthly','branches','categories','users','comparison','performance'],true))integration_assert(($reportTotals['amount']??0)===$expectedCost,'Grouped report disagrees with operating cost: '.$reportType);
    if($reportType==='movements')integration_assert(($reportTotals['amount']??0)===0,'Cash/bank outflows and actual refunds do not reconcile');
}
$dueReport=expense_center_rows($companyA,expense_center_filters(['report'=>'liabilities']));
integration_assert(count($dueReport)>0&&array_sum(array_column($dueReport,'amount'))===$expectedCost,'Employee liability report disagrees with approved personal expenses');
echo "PASS: all 19 report queries, exact grouped cost/employee liabilities and reconciled real cash/bank movements.\n";
echo "PASS: draft/edit/version/retry/resubmit, automatic/threshold policies, exact discount/extra and branch review ceilings.\n";
echo "PASS: expense migrations twice, cash reconciliation, refunds, employee liability, retries, closed shifts, bank account and tenant boundaries.\n";

// Synthetic turnover above PHP_INT_MAX must net exactly, without floating point.
db()->beginTransaction();
try {
    $hugeShift=insert_fixture("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at) VALUES(?,?,?,?,NOW())",[$companyA,$register,$userA,17]);
    foreach(['in','in','out','out'] as $direction) {
        query('INSERT INTO cash_shift_adjustments(company_id,shift_id,direction,amount,reason,created_by) VALUES(?,?,?,?,?,?)',[$companyA,$hugeShift,$direction,(string)PHP_INT_MAX,'CI integer boundary',$userA]);
    }
    integration_assert(cashbox_expected_cash($companyA,$hugeShift)===17,'Large offsetting cash turnover lost precision');
    integration_assert(cashbox_shift_totals($companyA,$hugeShift)['incoming']==='18446744073709551614','Gross cash turnover was truncated');
    query('INSERT INTO cash_shift_adjustments(company_id,shift_id,direction,amount,reason,created_by) VALUES(?,?,?,?,?,?)',[$companyA,$hugeShift,'in',(string)PHP_INT_MAX,'CI excessive balance',$userA]);
    expense_expect_blocked(fn()=>cashbox_expected_cash($companyA,$hugeShift),'Unrepresentable cash balance was silently truncated');
} finally {db()->rollBack();}
echo "PASS: exact cash balance with gross turnover above PHP_INT_MAX and explicit net overflow rejection.\n";

require_once $root.'/src/company_resources.php';
db()->beginTransaction();
try {
    $newTenant=insert_fixture('INSERT INTO companies(name,slug) VALUES(?,?)',['CI fresh company','ci-fresh-'.bin2hex(random_bytes(5))]);
    company_initialize_branches($newTenant);company_initialize_branches($newTenant);
    $newUser=insert_fixture('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[$newTenant,'fresh-'.bin2hex(random_bytes(5)),password_hash('disposable password',PASSWORD_DEFAULT),'CI fresh user','operator']);
    company_assign_new_user_branch($newTenant,$newUser);
    expense_initialize_categories($newTenant);expense_initialize_categories($newTenant);
    integration_assert((int)query('SELECT COUNT(*) FROM branches WHERE company_id=?',[$newTenant])->fetchColumn()===1,'New company has duplicate or missing central branch');
    integration_assert((int)query('SELECT COUNT(*) FROM cash_registers WHERE company_id=?',[$newTenant])->fetchColumn()===1,'New company has duplicate or missing register');
    integration_assert((int)query('SELECT COUNT(*) FROM expense_categories WHERE company_id=?',[$newTenant])->fetchColumn()===13,'New company default categories are missing or duplicated');
    integration_assert((int)query('SELECT COUNT(*) FROM user_branch_assignments WHERE company_id=? AND user_id=? AND is_active=1 AND is_default=1',[$newTenant,$newUser])->fetchColumn()===1,'New user lacks active default branch');
    expense_expect_blocked(fn()=>company_assign_new_user_branch($companyA,$newUser),'New user provisioning accepted cross-company assignment');
} finally {db()->rollBack();}
echo "PASS: atomic new-company central branch/register/category provisioning and new-user branch isolation.\n";

db()->beginTransaction();
try {
    $collectionBranch=insert_fixture('INSERT INTO branches(company_id,branch_number,branch_code,name) VALUES(?,?,?,?)',[$companyA,889,'889','CI collection branch']);
    $branchInvoice=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-BRANCH-RECEIPTS',$customerA,$userA,300,'cash',date('Y-m-d'),$branch]);
    foreach([[$branch,100],[$collectionBranch,200]] as [$collectAt,$value])query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'cash',?,NOW(),?,?)",[$companyA,$branchInvoice,$value,$userA,$collectAt]);
    $branchFilter=report_filters_default();$branchFilter['invoice_number']='CI-BRANCH-RECEIPTS';$branchFilter['branch_id']=(string)$branch;
    integration_assert((int)invoice_report($companyA,$branchFilter)['summary']['total']===300,'Issuing branch report lost invoice sales');
    integration_assert((int)invoice_payment_report($companyA,$branchFilter)['summary']['cash_paid']===100,'Collection branch report used invoice issuing branch');
    $branchFilter['branch_id']=(string)$collectionBranch;
    integration_assert((int)invoice_payment_report($companyA,$branchFilter)['summary']['cash_paid']===200,'Other collection branch lost actual receipts');
    $_SESSION['user']['role']='operator';
    expense_expect_blocked(fn()=>invoice_payment_report($companyA,$branchFilter),'Unassigned branch report was exposed to operator');
    $branchFilter['branch_id']='';
    integration_assert((int)invoice_payment_report($companyA,$branchFilter)['summary']['cash_paid']===100,'All branches filter bypassed operator branch assignment');
} finally {db()->rollBack();$_SESSION['user']['role']='company_admin';}
echo "PASS: issuing versus collecting branch reports, actual receipt totals and operator branch isolation.\n";

$guardBranch=insert_fixture('INSERT INTO branches(company_id,branch_number,branch_code,name) VALUES(?,?,?,?)',[$companyA,890,'890','CI revoked cash branch']);
$guardRegister=insert_fixture('INSERT INTO cash_registers(company_id,branch_id,name) VALUES(?,?,?)',[$companyA,$guardBranch,'CI revoked register']);
$guardShift=insert_fixture('INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at) VALUES(?,?,?,?,NOW())',[$companyA,$guardRegister,$userA,50]);
query('INSERT INTO user_branch_assignments(company_id,user_id,branch_id,is_active,is_default) VALUES(?,?,?,1,0)',[$companyA,$userA,$guardBranch]);
$_SESSION['user']['role']='operator';
expense_expect_blocked(fn()=>cashbox_add_adjustment($companyA,$guardShift,$userA,'out',51,'CI too much cash'),'Manual cash adjustment overdrew the shift');
cashbox_add_adjustment($companyA,$guardShift,$userA,'in',100,'CI actual cash in');
integration_assert(cashbox_expected_cash($companyA,$guardShift)===150,'Valid manual cash entry was lost');
query('UPDATE user_branch_assignments SET is_active=0 WHERE company_id=? AND user_id=? AND branch_id=?',[$companyA,$userA,$guardBranch]);
expense_expect_blocked(fn()=>cashbox_add_adjustment($companyA,$guardShift,$userA,'out',1,'CI revoked access'),'Revoked branch retained manual cash access');
expense_expect_blocked(fn()=>cashbox_close_shift($companyA,$guardShift,$userA,150,'CI revoked closure'),'Revoked branch retained shift close access');
integration_assert(cashbox_expected_cash($companyA,$guardShift)===150 && query('SELECT status FROM cash_shifts WHERE id=?',[$guardShift])->fetchColumn()==='open','Rejected revoked-branch mutation changed cash or shift');
$_SESSION['user']['role']='company_admin';
echo "PASS: manual cash overdraft rejection and revoked-branch mutation/close denial with unchanged balance.\n";

/* Subscription migration and multi-tenant grace controls in disposable CI DB. */
require_once $root.'/src/subscriptions.php';
foreach ([1,2] as $attempt) apply_sql_fixture($root.'/database/migrations/031_company_subscriptions.sql');
integration_assert(sodoryar_subscription_ready(),'Subscription tables missing after migration 031');
integration_assert(sodoryar_company_subscription($companyA)===null && sodoryar_company_subscription($companyB)===null,'Migration unexpectedly subscribed or blocked existing tenants');
$start=date('Y-m-d',strtotime('-2 months'));
$end=date('Y-m-d',strtotime('-2 days'));
sodoryar_subscription_save($companyA,$start,$end,100000,2,50000,'active',$userA);
$state=sodoryar_company_entitlement($companyA);
integration_assert($state['state']==='grace' && $state['grace_days_left']===2 && $state['allowed'],'Grace entitlement incorrect after first subscription');
integration_assert(sodoryar_company_entitlement($companyB)['state']==='unassigned','Other company affected by subscription');
integration_assert((int)query('SELECT COUNT(*) FROM company_subscription_events WHERE company_id=?',[$companyA])->fetchColumn()===1,'First subscription history missing');
sodoryar_subscription_save($companyA,$start,date('Y-m-d',strtotime('+1 month')),100000,2,200000,'active',$userA);
integration_assert(sodoryar_company_entitlement($companyA)['state']==='active','Renewal did not restore access');
integration_assert((int)query('SELECT COUNT(*) FROM company_subscription_events WHERE company_id=?',[$companyA])->fetchColumn()===2,'Renewal history missing');
sodoryar_subscription_save($companyA,$start,date('Y-m-d',strtotime('+1 month')),100000,2,200000,'suspended',$userA);
integration_assert(sodoryar_company_entitlement($companyA)['state']==='suspended','Suspension did not block access');
integration_assert(sodoryar_company_entitlement($companyB)['allowed']===true,'Company B access changed by company A subscription');
echo "PASS: rerunnable subscriptions migration, grace, suspension, renewal audit and tenant isolation.\\n";

/* Keep the disposable browser finance fixture independent of the subscription
 * state-machine test: company A is suspended above on purpose, but must be
 * eligible for the subsequent real-login E2E. Do not weaken production checks. */
query('DELETE FROM company_subscription_events WHERE company_id=?',[$companyA]);
query('DELETE FROM company_subscriptions WHERE company_id=?',[$companyA]);
integration_assert(sodoryar_company_entitlement($companyA)['state']==='unassigned',
    'Subscription fixture cleanup did not restore the E2E company to opt-in legacy access');

/* Invoice refund migration: actual cash payout preserves the historic receipt and shift. */
foreach([1,2] as $pass)apply_sql_fixture($root.'/database/migrations/032_invoice_void_refunds.sql');
integration_assert(invoice_void_refunds_ready(),'Invoice refund schema missing');
db()->beginTransaction();
try {
    query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$companyA])->fetch();
    $refundBranch=$branch;
    $refundRegister=insert_fixture('INSERT INTO cash_registers(company_id,branch_id,name) VALUES(?,?,?)',[$companyA,$refundBranch,'CI invoice refund register']);
    $originalShift=insert_fixture("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at,status) VALUES(?,?,?,?,NOW(),'open')",[$companyA,$refundRegister,$userA,1000]);
    $refundInvoice=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-REFUND-VOID',$customerA,$userA,500,'cash',date('Y-m-d'),$refundBranch]);
    $receiptId=insert_fixture("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id,cash_shift_id) VALUES(?,?,'cash',500,NOW(),?,?,?)",[$companyA,$refundInvoice,$userA,$refundBranch,$originalShift]);
    integration_assert(cashbox_expected_cash($companyA,$originalShift)===1500,'Original receipt missing');
    invoice_refund_for_void($companyA,$refundInvoice,[]);
    integration_assert((int)query('SELECT COUNT(*) FROM invoice_void_refunds WHERE company_id=? AND invoice_id=?',[$companyA,$refundInvoice])->fetchColumn()===0,
        'Optional void refund unexpectedly created a cash or POS payout');
    query("UPDATE cash_shifts SET status='approved',closed_at=NOW(),expected_cash=1500,declared_cash=1500,difference_cash=0 WHERE id=? AND company_id=?",[$originalShift,$companyA]);
    query("UPDATE cash_shifts SET status='approved',closed_at=NOW() WHERE company_id=? AND operator_id=? AND status='open'",[$companyA,$userA]);
    $payoutShift=insert_fixture("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at,status) VALUES(?,?,?,?,NOW(),'open')",[$companyA,$refundRegister,$userA,900]);
    invoice_refund_for_void($companyA,$refundInvoice,['refund_confirmed'=>'1','refund_reference'=>[$receiptId=>'CI real refund']]);
    query('INSERT INTO invoice_voids(invoice_id,company_id,voided_by,reason) VALUES(?,?,?,?)',[$refundInvoice,$companyA,$userA,'CI full confirmed refund']);
    integration_assert(cashbox_expected_cash($companyA,$originalShift)===1000,'Canceled invoice receipt still included in operational cashbox');
    $originalShiftTotals=cashbox_shift_totals($companyA,$originalShift);
    integration_assert($originalShiftTotals['receipts']===0
        && $originalShiftTotals['cash']===0,
        'Canceled invoice receipt must be excluded from cashbox operational totals.');
    $refundShiftTotals=cashbox_shift_totals($companyA,$payoutShift);
    integration_assert($refundShiftTotals['cash']===0
        && $refundShiftTotals['outgoing']===0,
        'Matching cash refund of canceled invoice must be excluded from operational totals.');
    integration_assert((int)query('SELECT expected_cash FROM cash_shifts WHERE id=? AND company_id=?',[$originalShift,$companyA])->fetchColumn()===1500,
        'The approved historical cash settlement was changed by refund posting.');
    integration_assert(cashbox_expected_cash($companyA,$payoutShift)===900,'Canceled invoice refund must not affect operational payout shift');
    integration_assert((int)query('SELECT COUNT(*) FROM invoice_void_refunds WHERE company_id=? AND invoice_id=?',[$companyA,$refundInvoice])->fetchColumn()===1,'Refund record absent');
    $refundAdjustmentId=(int)query('SELECT cash_adjustment_id FROM invoice_void_refunds WHERE company_id=? AND invoice_id=?',[$companyA,$refundInvoice])->fetchColumn();
    $cashAuditFilter=report_filters_default();
    $cashAuditFilter['date_from']=date('Y-m-d');
    $cashAuditFilter['date_to']=date('Y-m-d');
    $unmodifiedCashAudit=financial_control_exceptions($companyA,$cashAuditFilter,100);
    integration_assert(!array_filter($unmodifiedCashAudit,static fn($issue)=>$issue['kind']==='استرداد نقدی بدون خروج وجه معتبر'
        && $issue['invoice']==='CI-REFUND-VOID'),
        'A valid cash refund was incorrectly reported as an unmatched cash outflow.');
    query('UPDATE cash_shift_adjustments SET amount=amount+1 WHERE id=? AND company_id=?',[$refundAdjustmentId,$companyA]);
    $tamperedCashAudit=financial_control_exceptions($companyA,$cashAuditFilter,100);
    integration_assert((bool)array_filter($tamperedCashAudit,static fn($issue)=>$issue['kind']==='استرداد نقدی بدون خروج وجه معتبر'
        && $issue['invoice']==='CI-REFUND-VOID'),
        'Cash refund amount mismatch escaped financial control report.');
    query('UPDATE cash_shift_adjustments SET amount=amount-1 WHERE id=? AND company_id=?',[$refundAdjustmentId,$companyA]);
    $refundFilter=report_filters_default();$refundFilter['invoice_number']='CI-REFUND-VOID';
    integration_assert((int)invoice_report($companyA,$refundFilter)['summary']['total']===0,'Voided invoice still in sales');
    integration_assert((int)invoice_payment_report($companyA,$refundFilter)['summary']['cash_paid']===0,'Voided invoice still in valid receipts');
} finally {db()->rollBack();}
echo "PASS: canceled invoice and matching refunds excluded from operational shift, sales and receipt totals; audit retained.\n";

require_once $root.'/src/invoice_revisions.php';
foreach([1,2] as $pass)apply_sql_fixture($root.'/database/migrations/033_invoice_revisions.sql');
integration_assert(invoice_revisions_ready(),'Invoice revisions schema missing');
foreach([1,2] as $pass)apply_sql_fixture($root.'/database/migrations/036_invoice_revision_evidence.sql');
integration_assert(invoice_revision_evidence_ready(),'Invoice revision evidence schema missing');
foreach([1,2] as $pass)apply_sql_fixture($root.'/database/migrations/037_invoice_credit_approvals.sql');
integration_assert(invoice_credit_approvals_ready(),'Explicit customer credit approval migration missing');
$revisionInvoice=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-REVISION',$customerA,$userA,1000,'cash',date('Y-m-d'),$branch]);
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'CI initial',1000)",[$companyA,$revisionInvoice]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'cash',800,NOW(),?,?)",[$companyA,$revisionInvoice,$userA,$branch]);
$revisionInput=['invoice_date'=>date('Y-m-d'),'reason'=>'CI correction of invoice charge','request_key'=>bin2hex(random_bytes(32)),'version'=>invoice_revision_version(query('SELECT * FROM invoices WHERE id=?',[$revisionInvoice])->fetch(),invoice_revision_items($companyA,$revisionInvoice)),'items'=>[['title'=>'CI corrected charge','price'=>'700','service_id'=>'']]];
expense_expect_blocked(fn()=>invoice_revision_save($companyA,$revisionInvoice,$revisionInput),
    'Unapproved overpayment was silently converted into customer credit');
integration_assert((int)query('SELECT total_amount FROM invoices WHERE id=? AND company_id=?',[$revisionInvoice,$companyA])->fetchColumn()===1000,
    'Unapproved overpayment revision changed the original invoice');
$revisionInput['approve_customer_credit']='1';
invoice_revision_save($companyA,$revisionInvoice,$revisionInput);invoice_revision_save($companyA,$revisionInvoice,$revisionInput);
$corrected=invoice_payment_totals($companyA,$revisionInvoice,700);
integration_assert($corrected['paid']===800&&$corrected['credit']===100&&$corrected['remaining']===0,'Approved invoice surplus was not credited exactly once');
$creditDashboard=dashboard_financial_snapshot($companyA);
integration_assert((int)$creditDashboard['credit_total']>=100,'Dashboard did not include explicitly approved credit');
[$creditHeaders,$creditDetails]=dashboard_detail($companyA,'credit_total',date('Y-m-d'),date('Y-m-01'));
$matchingCredit=array_values(array_filter($creditDetails,static fn($row)=>str_contains((string)$row[0],'CI-REVISION')));
integration_assert(count($matchingCredit)===1 && ($matchingCredit[0][4]??null)===money(100),
    'Dashboard credit drilldown did not equal the approved invoice amount');
integration_assert((int)query('SELECT total_amount FROM invoices WHERE company_id=? AND id=?',[$companyA,$revisionInvoice])->fetchColumn()===700,'Invoice revision total mismatch');
integration_assert((int)query('SELECT COUNT(*) FROM invoice_revisions WHERE company_id=? AND invoice_id=?',[$companyA,$revisionInvoice])->fetchColumn()===1,'Revision retry created duplicate');
$revisionEvidenceId=(int)query('SELECT id FROM invoice_revisions WHERE company_id=? AND invoice_id=?',[$companyA,$revisionInvoice])->fetchColumn();
$evidenceBytes="%PDF-1.4\n%CI fixture supporting document\n";
query('INSERT INTO invoice_revision_evidence(company_id,invoice_id,revision_id,uploaded_by,file_name,mime_type,content_sha256,file_size,file_bytes) VALUES(?,?,?,?,?,?,?,?,?)',
    [$companyA,$revisionInvoice,$revisionEvidenceId,$userA,'invoice-evidence.pdf','application/pdf',hash('sha256',$evidenceBytes),strlen($evidenceBytes),$evidenceBytes]);
$evidenceRead=query('SELECT file_bytes,content_sha256 FROM invoice_revision_evidence WHERE company_id=? AND invoice_id=? AND revision_id=?',
    [$companyA,$revisionInvoice,$revisionEvidenceId])->fetch();
integration_assert($evidenceRead && hash_equals($evidenceRead['content_sha256'],hash('sha256',$evidenceRead['file_bytes'])),
    'Immutable supporting evidence was not persisted correctly');
integration_assert(!query('SELECT id FROM invoice_revision_evidence WHERE company_id=? AND revision_id=?',[$companyB,$revisionEvidenceId])->fetch(),
    'Cross-company supporting evidence leaked');
expense_expect_blocked(fn()=>invoice_revision_save($companyA,$revisionInvoice,array_replace($revisionInput,['request_key'=>bin2hex(random_bytes(32))])),'Stale invoice revision accepted');
echo "PASS: invoice revision audit, idempotency, immutable original receipts and credit.\n";

$directInvoice=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-REVISION-DIRECT',$customerA,$userA,300,'cash',date('Y-m-d'),$branch]);
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'CI direct total',300)",[$companyA,$directInvoice]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'cash',200,NOW(),?,?)",[$companyA,$directInvoice,$userA,$branch]);
$directInput=['invoice_date'=>date('Y-m-d'),'reason'=>'CI direct total invoice correction','request_key'=>bin2hex(random_bytes(32)),
    'version'=>invoice_revision_version(query('SELECT * FROM invoices WHERE id=?',[$directInvoice])->fetch(),invoice_revision_items($companyA,$directInvoice)),
    'total_amount'=>'۴۵۰','items'=>[['title'=>'CI direct total','price'=>'300','service_id'=>'']]];
invoice_revision_save($companyA,$directInvoice,$directInput);
integration_assert((int)query('SELECT total_amount FROM invoices WHERE company_id=? AND id=?',[$companyA,$directInvoice])->fetchColumn()===450,
    'Direct total edit did not update the invoice amount');
integration_assert((int)query('SELECT price FROM invoice_items WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice])->fetchColumn()===450,
    'Direct total edit did not reconcile the item ledger');
$directTotals=invoice_payment_totals($companyA,$directInvoice,450);
integration_assert($directTotals['paid']===200 && $directTotals['remaining']===250 && $directTotals['credit']===0,
    'Direct total edit changed actual receipt or financial balance');
integration_assert((int)query('SELECT COUNT(*) FROM invoice_revisions WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice])->fetchColumn()===1,
    'Direct total correction missing financial revision audit');
echo "PASS: direct invoice total correction preserves item ledger, receipts and audit.\n";

$directBeforeReceipt=get_invoice_payment_rows($companyA,$directInvoice);
$directInvoiceSnapshot=query('SELECT * FROM invoices WHERE company_id=? AND id=?',[$companyA,$directInvoice])->fetch();
$correctedReceiptInput=[
    'invoice_date'=>date('Y-m-d'),'reason'=>'CI documented correction of received cash amount',
    'evidence_reference'=>'CI-CASH-RECEIPT-001','request_key'=>bin2hex(random_bytes(32)),
    'version'=>invoice_revision_version($directInvoiceSnapshot,invoice_revision_items($companyA,$directInvoice)),
    'payment_version'=>invoice_revision_payment_version($directBeforeReceipt),
    'total_amount'=>'450','items'=>[['title'=>'CI direct total','price'=>'450','service_id'=>'']],
    'payments'=>[[
        'id'=>(string)$directBeforeReceipt[0]['id'],'method'=>'cash','amount'=>'۳۵۰',
        'terminal'=>'','tracking'=>'','reference'=>''
    ]]
];
invoice_revision_save($companyA,$directInvoice,$correctedReceiptInput);
$correctedReceipt=query('SELECT amount FROM invoice_payments WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice])->fetchColumn();
integration_assert((int)$correctedReceipt===350,'Documented receipt correction did not update stored amount');
$directTotals=invoice_payment_totals($companyA,$directInvoice,450);
integration_assert($directTotals['paid']===350 && $directTotals['remaining']===100 && $directTotals['credit']===0,
    'Corrected receipt was not reflected in invoice due calculation');
integration_assert((int)query('SELECT total_amount FROM invoices WHERE company_id=? AND id=?',[$companyA,$directInvoice])->fetchColumn()===450,
    'Changing received amount unexpectedly modified invoice total');
integration_assert((int)query('SELECT COUNT(*) FROM invoice_revisions WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice])->fetchColumn()===2,
    'Documented received amount correction was not preserved as a second revision');
integration_assert((bool)query("SELECT id FROM invoice_revisions WHERE company_id=? AND invoice_id=? AND reason LIKE '%CI-CASH-RECEIPT-001%'",
    [$companyA,$directInvoice])->fetch(),'Correction evidence missing from revision history');
echo "PASS: corrected receipt amount updates actual financial totals and preserves documented history.\n";

// Remove the extra integration fixture before browser E2E so its expected
// invoice counters and accounting balances remain unchanged.
query('DELETE FROM invoice_revisions WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice]);
query('DELETE FROM invoice_payments WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice]);
query('DELETE FROM invoice_items WHERE company_id=? AND invoice_id=?',[$companyA,$directInvoice]);
query('DELETE FROM invoices WHERE company_id=? AND id=?',[$companyA,$directInvoice]);


require_once $root.'/src/bank_reconciliation.php';
foreach([1,2] as $pass)apply_sql_fixture($root.'/database/migrations/034_bank_reconciliation.sql');
integration_assert(bank_reconciliation_ready(),'Bank reconciliation schema missing');
$bankInvoice=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-BANK-MATCH',$customerA,$userA,800,'pos',date('Y-m-d'),$branch]);
$bankTerminal=insert_fixture('INSERT INTO pos_settings(company_id,brand,is_active) VALUES(?,?,1)',[$companyA,'CI bank reconciliation terminal']);
query('INSERT INTO pos_account_registry(company_id,terminal_id,account_id,terminal_number) VALUES(?,?,?,?)',[$companyA,$bankTerminal,$account,'987654321']);
db()->beginTransaction();
try {
    $bankPayment=insert_fixture("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,terminal_id,tracking_number,paid_at,created_by,branch_id) VALUES(?,?,'pos',800,?,'CI-TRACK',NOW(),?,?)",[$companyA,$bankInvoice,$bankTerminal,$userA,$branch]);
    bank_snapshot_pos_receipt($companyA,$bankInvoice,$bankPayment,$userA,['method'=>'pos','terminal'=>$bankTerminal]);
    db()->commit();
}catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
integration_assert((int)query('SELECT account_id FROM invoice_payment_bank_snapshot WHERE company_id=? AND payment_id=?',[$companyA,$bankPayment])->fetchColumn()===$account,'Receipt destination snapshot missing');
$bankInput=['account_id'=>(string)$account,'entry_date'=>jalali_datetime(date('Y-m-d'),true),'direction'=>'credit','amount'=>'800','reference'=>'CI statement 987','description'=>'CI independently observed settlement','confirmed'=>'1'];
bank_statement_add($bankInput);bank_statement_add($bankInput);
$bankStatement=(int)query('SELECT id FROM bank_statement_entries WHERE company_id=? AND account_id=? AND reference=?',[$companyA,$account,'CI statement 987'])->fetchColumn();
integration_assert((int)query('SELECT COUNT(*) FROM bank_statement_entries WHERE company_id=? AND reference=?',[$companyA,'CI statement 987'])->fetchColumn()===1,'Statement retry duplicated');
$bankMatch=['statement_id'=>(string)$bankStatement,'event'=>'invoice_pos:'.$bankPayment,'amount'=>'300','request_key'=>bin2hex(random_bytes(32))];
bank_match_statement($bankMatch);bank_match_statement($bankMatch);
expense_expect_blocked(fn()=>bank_match_statement(array_replace($bankMatch,['amount'=>'501','request_key'=>bin2hex(random_bytes(32))])),'Bank statement over-allocation accepted');
bank_match_statement(array_replace($bankMatch,['amount'=>'500','request_key'=>bin2hex(random_bytes(32))]));
integration_assert((int)query('SELECT SUM(amount) FROM bank_reconciliation_links WHERE company_id=? AND statement_id=?',[$companyA,$bankStatement])->fetchColumn()===800,'Partial bank reconciliation not exact');
integration_assert(bank_receipt_is_matched($companyA,$bankPayment),'Matched POS receipt not locked');
echo "PASS: bank destination snapshots, rerunnable migration, statement idempotency, partial allocation and over-allocation rejection.\n";

/* Regression: unmatched historical POS, optional void refunds and cash-shift
 * migration gaps are not actual financial mismatches. A broken item sum is. */
$auditDay=date('Y-m-d');
$auditFixtureIds=[];
$legacyPos=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-LEGACY-POS-AUDIT',$customerA,$userA,600,'pos',$auditDay,$branch]);
$auditFixtureIds[]=$legacyPos;
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'Legacy POS item',600)",[$companyA,$legacyPos]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,legacy_invoice_id,branch_id) VALUES(?,?,'pos',600,NOW(),?,?,?)",
    [$companyA,$legacyPos,$userA,$legacyPos,$branch]);
$modernPos=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-PENDING-BANK-AUDIT',$customerA,$userA,700,'pos',$auditDay,$branch]);
$auditFixtureIds[]=$modernPos;
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'Pending POS item',700)",[$companyA,$modernPos]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,terminal_id,tracking_number,paid_at,created_by,branch_id) VALUES(?,?,'pos',700,?,'CI-PENDING-BANK',NOW(),?,?)",
    [$companyA,$modernPos,$bankTerminal,$userA,$branch]);
$legacyNoItems=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-LEGACY-NO-ITEMS',$customerA,$userA,600,'cash',$auditDay,$branch]);
$auditFixtureIds[]=$legacyNoItems;
// A historical invoice without an invoice_items snapshot is not a proven mismatch.
$unassignedCash=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-UNASSIGNED-CASH-AUDIT',$customerA,$userA,650,'cash',$auditDay,$branch]);
$auditFixtureIds[]=$unassignedCash;
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'Unassigned cash receipt',650)",[$companyA,$unassignedCash]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'cash',650,NOW(),?,?)",
    [$companyA,$unassignedCash,$userA,$branch]);
$unknownTerminal=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-UNKNOWN-TERMINAL-AUDIT',$customerA,$userA,725,'pos',$auditDay,$branch]);
$auditFixtureIds[]=$unknownTerminal;
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'Unknown terminal receipt',725)",[$companyA,$unknownTerminal]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,tracking_number,paid_at,created_by,branch_id) VALUES(?,?,'pos',725,'CI-UNKNOWN-TERMINAL',NOW(),?,?)",
    [$companyA,$unknownTerminal,$userA,$branch]);
$crossBranchCash=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-CROSS-BRANCH-CASH',$customerA,$userA,875,'cash',$auditDay,$branch]);
$auditFixtureIds[]=$crossBranchCash;
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'Cross branch receipt',875)",[$companyA,$crossBranchCash]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id,cash_shift_id) VALUES(?,?,'cash',875,NOW(),?,?,?)",
    [$companyA,$crossBranchCash,$userA,$branch,$guardShift]);
$optionalVoid=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-OPTIONAL-VOID-AUDIT',$customerA,$userA,500,'cash',$auditDay,$branch]);
$auditFixtureIds[]=$optionalVoid;
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,legacy_invoice_id,branch_id) VALUES(?,?,'cash',500,NOW(),?,?,?)",
    [$companyA,$optionalVoid,$userA,$optionalVoid,$branch]);
query("INSERT INTO invoice_voids(invoice_id,company_id,voided_by,reason) VALUES(?,?,?,'CI optional refund not posted')",
    [$optionalVoid,$companyA,$userA]);
$trueMismatch=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',
    [$companyA,'CI-ACTUAL-MISMATCH',$customerA,$userA,900,'cash',$auditDay,$branch]);
$auditFixtureIds[]=$trueMismatch;
query("INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,NULL,'Real item discrepancy',800)",
    [$companyA,$trueMismatch]);
$controlAudit=financial_control_exceptions($companyA,['date_from'=>$auditDay,'date_to'=>$auditDay,'branch_id'=>''],200);
foreach(['CI-LEGACY-POS-AUDIT','CI-PENDING-BANK-AUDIT','CI-LEGACY-NO-ITEMS','CI-UNASSIGNED-CASH-AUDIT','CI-UNKNOWN-TERMINAL-AUDIT','CI-OPTIONAL-VOID-AUDIT'] as $name)
    integration_assert(!array_filter($controlAudit,static fn($issue)=>$issue['invoice']===$name),
        'Normal historical/pending/refund-optional invoice incorrectly marked as a mismatch: '.$name);
integration_assert((bool)array_filter($controlAudit,static fn($issue)=>
    $issue['invoice']==='CI-ACTUAL-MISMATCH' && $issue['kind']==='عدم تطابق اقلام و جمع فاکتور'),
    'True item-ledger mismatch must remain visible as an actionable control issue');
integration_assert((bool)array_filter($controlAudit,static fn($issue)=>
    $issue['invoice']==='CI-CROSS-BRANCH-CASH' && $issue['kind']==='تعارض شعبه دریافت نقدی با صندوق'),
    'A documented cash shift from the wrong branch must remain an actionable mismatch');
query('DELETE FROM invoice_voids WHERE company_id=? AND invoice_id=?',[$companyA,$optionalVoid]);
foreach($auditFixtureIds as $fixtureId){
    query('DELETE FROM invoice_payments WHERE company_id=? AND invoice_id=?',[$companyA,$fixtureId]);
    query('DELETE FROM invoice_items WHERE company_id=? AND invoice_id=?',[$companyA,$fixtureId]);
    query('DELETE FROM invoices WHERE company_id=? AND id=?',[$companyA,$fixtureId]);
}
echo "PASS: no false discrepancies for legacy receipts, pending bank matches and optional refunds; true mismatch retained.\n";


foreach([1,2] as $pass)apply_sql_fixture($root.'/database/migrations/035_invoice_credit_refunds.sql');
integration_assert(invoice_credit_refunds_ready(),'Credit refund schema missing');
$creditRegister=insert_fixture('INSERT INTO cash_registers(company_id,branch_id,name) VALUES(?,?,?)',[$companyA,$branch,'CI credit refund register']);
query("UPDATE cash_shifts SET status='approved',closed_at=NOW() WHERE company_id=? AND operator_id=? AND status='open'",[$companyA,$userA]);
$creditShift=insert_fixture("INSERT INTO cash_shifts(company_id,register_id,operator_id,opening_cash,started_at,status) VALUES(?,?,?,?,NOW(),'open')",[$companyA,$creditRegister,$userA,1000]);
$creditPayment=(int)query('SELECT id FROM invoice_payments WHERE company_id=? AND invoice_id=?',[$companyA,$revisionInvoice])->fetchColumn();
$creditInput=['payment_id'=>$creditPayment,'amount'=>'40','request_key'=>bin2hex(random_bytes(32)),'reference'=>'CI credit payout first','reason'=>'CI actual customer credit refund','refund_confirmed'=>'1'];
$creditBeforePayout=dashboard_financial_snapshot($companyA)['credit_total'];
integration_assert($creditBeforePayout>=100,'Expected refundable customer credit missing');
invoice_refund_credit($companyA,$revisionInvoice,$creditInput);invoice_refund_credit($companyA,$revisionInvoice,$creditInput);
integration_assert(invoice_payment_totals($companyA,$revisionInvoice,700)['credit']===60,'Credit refund or retry mismatch');
integration_assert(cashbox_expected_cash($companyA,$creditShift)===960,'Cash payout duplicated or missing');
expense_expect_blocked(fn()=>invoice_refund_credit($companyA,$revisionInvoice,array_replace($creditInput,['amount'=>'61','request_key'=>bin2hex(random_bytes(32)),'reference'=>'CI excess credit'])),'Excess credit refund accepted');
invoice_refund_credit($companyA,$revisionInvoice,array_replace($creditInput,['amount'=>'60','request_key'=>bin2hex(random_bytes(32)),'reference'=>'CI final credit']));
$netCredit=invoice_payment_totals($companyA,$revisionInvoice,700);
integration_assert($netCredit['credit']===0&&$netCredit['paid']===700&&$netCredit['gross_paid']===800&&$netCredit['refunded']===100,'Credit settlement corrupted sale or receipt');
integration_assert(cashbox_expected_cash($companyA,$creditShift)===900,'Second partial payout incorrect');
$dbReport=dashboard_financial_snapshot($companyA);
integration_assert($dbReport['credit_total']===$creditBeforePayout-100,'Dashboard credit did not decline by exactly the refunded amount');
echo "PASS: multiple partial credit refunds, exact net balance, idempotency and cash control.\n";

/* Cash invoice visibility: ledger-backed, legacy branchless, and tenant isolation. */
$_SESSION['user']=['id'=>$userA,'company_id'=>$companyA,'full_name'=>'CI manager','role'=>'company_admin'];
$cashDay=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
[$cashJy,$cashJm]=gregorian_to_jalali((int)substr($cashDay,0,4),(int)substr($cashDay,5,2),(int)substr($cashDay,8,2));
$cashMonthStart=jalali_to_gregorian_date(sprintf('%04d/%02d/01',$cashJy,$cashJm));
$dailyFilter=report_filters_default();
$dailyFilter['date_from']=$cashDay;$dailyFilter['date_to']=$cashDay;
$monthlyFilter=$dailyFilter;$monthlyFilter['date_from']=$cashMonthStart;
$cashBaselineDay=invoice_report($companyA,$dailyFilter)['summary'];
$cashBaselineMonth=invoice_report($companyA,$monthlyFilter)['summary'];
$cashBaselineSnapshot=dashboard_financial_snapshot($companyA);
$cashTrendBefore=invoice_management_trend($companyA);

$visibleCash=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-CASH-VISIBLE',$customerA,$userA,1700,'cash',date('Y-m-d'),$branch]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'cash',1700,NOW(),?,?)",[$companyA,$visibleCash,$userA,$branch]);
$legacyCash=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,NULL)',[$companyA,'CI-CASH-LEGACY',$customerA,$userA,900,'cash',date('Y-m-d')]);
$foreignCash=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date) VALUES(?,?,?,?,?,?,?)',[$companyB,'CI-CASH-FOREIGN',$customerB,$userB,400,'cash',date('Y-m-d')]);
$cashFilters=invoice_management_filters(['method'=>'cash','size'=>'100']);
$cashReport=invoice_management_data($companyA,$cashFilters);
$cashIndexed=[];
foreach($cashReport['rows'] as $row) $cashIndexed[$row['invoice_number']]=$row;
integration_assert(isset($cashIndexed['CI-CASH-VISIBLE']),'A valid cash invoice disappeared from cash-filtered management report');
integration_assert((int)$cashIndexed['CI-CASH-VISIBLE']['paid_amount']===1700,'Cash receipt amount missing from management report');
integration_assert(isset($cashIndexed['CI-CASH-LEGACY']),'A legacy cash invoice without payment rows or branch disappeared');
integration_assert((int)$cashIndexed['CI-CASH-LEGACY']['cash_count']>0,'Legacy cash payment method is not classified correctly');
integration_assert(!isset($cashIndexed['CI-CASH-FOREIGN']),'Cross-company cash invoice exposed to another tenant');
$recentCash=query("SELECT i.id FROM invoices i LEFT JOIN customers c ON c.id=i.customer_id AND c.company_id=i.company_id WHERE i.company_id=? AND i.id IN (?,?)",[$companyA,$visibleCash,$legacyCash])->fetchAll();
integration_assert(count($recentCash)===2,'Cash invoices do not survive recent invoice listing joins');
$cashDayResult=invoice_report($companyA,$dailyFilter)['summary'];
$cashMonthResult=invoice_report($companyA,$monthlyFilter)['summary'];
integration_assert((int)$cashDayResult['qty']===(int)$cashBaselineDay['qty']+2,'Daily service count omitted paid or legacy cash invoice');
integration_assert((int)$cashDayResult['total']===(int)$cashBaselineDay['total']+2600,'Daily sales omitted or doubled cash invoices');
integration_assert((int)$cashMonthResult['qty']===(int)$cashBaselineMonth['qty']+2,'Solar-month service count omitted cash invoice');
integration_assert((int)$cashMonthResult['total']===(int)$cashBaselineMonth['total']+2600,'Solar-month sales omitted or doubled cash invoices');
$cashDayFiltered=$dailyFilter;$cashDayFiltered['payment_type']='cash';
$cashMonthFiltered=$monthlyFilter;$cashMonthFiltered['payment_type']='cash';
foreach([$cashDayFiltered,$cashMonthFiltered] as $cashFilter){
    $cashSelected=invoice_report($companyA,$cashFilter);
    $cashNumbers=array_column($cashSelected['rows'],'invoice_number');
    integration_assert(in_array('CI-CASH-VISIBLE',$cashNumbers,true),'Cash filter omitted ledger-backed document');
    integration_assert(in_array('CI-CASH-LEGACY',$cashNumbers,true),'Cash filter omitted legacy document without receipt row');
    integration_assert(!in_array('CI-CASH-FOREIGN',$cashNumbers,true),'Cash report crossed tenant boundary');
    // No payment ledger entry exists for CI-CASH-LEGACY; it is a sale, not proof of cash collection.
}
$cashAfterSnapshot=dashboard_financial_snapshot($companyA);
integration_assert($cashAfterSnapshot['cash_today']===$cashBaselineSnapshot['cash_today']+1700,'Today cash receipt must include recorded payment exactly once');
integration_assert($cashAfterSnapshot['cash_month']===$cashBaselineSnapshot['cash_month']+1700,'Solar-month cash receipts omitted registered payment');
integration_assert($cashAfterSnapshot['receipts_today']===$cashBaselineSnapshot['receipts_today']+1700,'Daily cash increased total receipts incorrectly');
integration_assert($cashAfterSnapshot['receipts_month']===$cashBaselineSnapshot['receipts_month']+1700,'Monthly cash increased total receipts incorrectly');
integration_assert($cashAfterSnapshot['pos_today']===$cashBaselineSnapshot['pos_today']&&$cashAfterSnapshot['pos_month']===$cashBaselineSnapshot['pos_month'],'Cash sale changed POS collections');
$cashTrendAfter=invoice_management_trend($companyA);
$trendLast=count($cashTrendAfter)-1;
integration_assert($cashTrendAfter[$trendLast]['sales']===$cashTrendBefore[$trendLast]['sales']+2600,'Daily revenue trend omitted or double counted cash sales');
integration_assert($cashTrendAfter[$trendLast]['receipts']===$cashTrendBefore[$trendLast]['receipts']+1700,'Daily cash receipt trend used invoice amount instead of actual receipt');

$managerCashFilters=invoice_management_filters(['method'=>'cash','date_from'=>$cashDay,'date_to'=>$cashDay,'size'=>'100']);
$managerCashRows=invoice_management_data($companyA,$managerCashFilters);
$managerInvoiceRows=[];
foreach($managerCashRows['rows'] as $entry)$managerInvoiceRows[$entry['invoice_number']]=$entry;
integration_assert((int)$managerInvoiceRows['CI-CASH-VISIBLE']['cash_amount']===1700,'Cash receipt column must show real paid money');
integration_assert((int)$managerInvoiceRows['CI-CASH-LEGACY']['cash_amount']===0,'Legacy no-receipt cash invoice must not fabricate collected funds');
ob_start();
render_invoice_cash_receipts($companyA,$managerCashFilters);
$cashMarkup=(string)ob_get_clean();
integration_assert(str_contains($cashMarkup,'ریز دریافت‌های نقدی واقعی'),'Cash receipts report is not visible');
integration_assert(str_contains($cashMarkup,'CI-CASH-VISIBLE'),'Cash ledger omitted real received cash');
integration_assert(!str_contains($cashMarkup,'CI-CASH-LEGACY'),'Cash ledger fabricated a legacy receipt');
integration_assert(!str_contains($cashMarkup,'CI-CASH-FOREIGN'),'Cash ledger leaked a separate tenant');
echo "PASS: independent cash receipts ledger, refund-aware amounts and invoice method filter.\n";
echo "PASS: daily and Solar Hijri monthly cash sales, net collections and receipt/sales separation.\n";
echo "PASS: real cash and legacy cash invoices appear in tenant-scoped management/recent queries.\n";

/* Additional end-to-end SQL regressions: historical POS, split cash/POS, and
 * void accounting stay separate from cash receipts without schema backfills. */
$posLegacyId=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,NULL)',[$companyA,'CI-POS-LEGACY',$customerA,$userA,330,'pos',$cashDay]);
$splitId=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-SPLIT-CASH-POS',$customerA,$userA,400,'cash',$cashDay,$branch]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'cash',100,NOW(),?,?)",[$companyA,$splitId,$userA,$branch]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'pos',300,NOW(),?,?)",[$companyA,$splitId,$userA,$branch]);
$oldPosReport=invoice_management_data($companyA,invoice_management_filters(['method'=>'pos','size'=>'100']));
$oldPosRows=array_column($oldPosReport['rows'],null,'invoice_number');
integration_assert(isset($oldPosRows['CI-POS-LEGACY']),'Historical POS without receipt is missing from POS-filtered reports');
integration_assert((int)$oldPosRows['CI-POS-LEGACY']['pos_amount']===0,'Historical POS without receipt fabricated collected funds');
$splitReport=invoice_management_data($companyA,invoice_management_filters(['method'=>'mixed','size'=>'100']));
$splitRows=array_column($splitReport['rows'],null,'invoice_number');
integration_assert(isset($splitRows['CI-SPLIT-CASH-POS']),'Mixed cash and POS invoice is missing from split-payment report');
integration_assert((int)$splitRows['CI-SPLIT-CASH-POS']['cash_amount']===100,'Mixed invoice cash side is incorrect');
integration_assert((int)$splitRows['CI-SPLIT-CASH-POS']['pos_amount']===300,'Mixed invoice POS side is incorrect');
integration_assert((int)$splitRows['CI-SPLIT-CASH-POS']['paid_amount']===400,'Mixed invoice receipt total is duplicated');
$voidFixture=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-CASH-VOID',$customerA,$userA,500,'cash',$cashDay,$branch]);
query('INSERT INTO invoice_voids(invoice_id,company_id,voided_by,reason) VALUES(?,?,?,?)',[$voidFixture,$companyA,$userA,'CI cash void without receipt']);
$voidFilter=invoice_management_filters(['method'=>'cash','status'=>'void','size'=>'100']);
$voidReport=invoice_management_data($companyA,$voidFilter);
$voidRows=array_column($voidReport['rows'],null,'invoice_number');
integration_assert(isset($voidRows['CI-CASH-VOID']),'Voided cash invoice disappeared from audit list');
integration_assert((int)$voidReport['summary']['invoiced']===0,'Voided cash invoices must not contribute to valid sales');
integration_assert((int)$voidReport['summary']['cash_total']===0,'Voided cash invoices must not contribute to collected cash');
integration_assert(!isset($splitRows['CI-CASH-FOREIGN']),'Mixed report leaked another company invoice');
echo "PASS: legacy POS, actual split cash/POS, void exclusion and cross-tenant financial reporting.\n";


/* Regression: document history and receipt totals must not be conflated. */
$changedMethodId=insert_fixture('INSERT INTO invoices(company_id,invoice_number,customer_id,user_id,total_amount,payment_type,invoice_date,branch_id) VALUES(?,?,?,?,?,?,?,?)',[$companyA,'CI-CASH-CHANGED-POS',$customerA,$userA,450,'cash',$cashDay,$branch]);
query("INSERT INTO invoice_payments(company_id,invoice_id,payment_method,amount,paid_at,created_by,branch_id) VALUES(?,?,'pos',450,NOW(),?,?)",[$companyA,$changedMethodId,$userA,$branch]);
$changedFilter=report_filters_default();$changedFilter['invoice_number']='CI-CASH-CHANGED-POS';$changedFilter['payment_type']='cash';
$changedReport=invoice_report($companyA,$changedFilter);
integration_assert((int)$changedReport['summary']['qty']===0,'Corrected POS receipt must not be counted as cash in financial reports');
$changedFilter['payment_type']='pos';
$changedPosReport=invoice_report($companyA,$changedFilter);
integration_assert((int)$changedPosReport['summary']['qty']===1,'Corrected POS document missing from effective payment report');
integration_assert((int)$changedPosReport['summary']['pos_paid']===450,'POS correction did not flow to effective receipts');
$changedManager=invoice_management_data($companyA,invoice_management_filters(['q'=>'CI-CASH-CHANGED-POS','method'=>'cash']));
integration_assert((int)$changedManager['summary']['invoice_count']===0,'Corrected POS receipt must not inflate cash document totals');
$changedManagerPos=invoice_management_data($companyA,invoice_management_filters(['q'=>'CI-CASH-CHANGED-POS','method'=>'pos']));
integration_assert((int)$changedManagerPos['summary']['invoice_count']===1
    && (int)$changedManagerPos['summary']['cash_total']===0
    && (int)$changedManagerPos['summary']['pos_total']===450,
    'Corrected POS receipt must appear exactly once in effective POS report');
$changedHistory=invoice_management_data($companyA,invoice_management_filters(['q'=>'CI-CASH-CHANGED-POS']));
integration_assert(count($changedHistory['rows'])===1
    && $changedHistory['rows'][0]['payment_type']==='cash',
    'Original cash document history must remain visible without being counted as cash receipts');
$cashOnlyAmount=invoice_management_filters(['q'=>'CI-CASH-VISIBLE','amount'=>'999999','method'=>'cash']);
ob_start();render_invoice_cash_receipts($companyA,$cashOnlyAmount);$noMatch=(string)ob_get_clean();
integration_assert(!str_contains($noMatch,'CI-CASH-VISIBLE'),'Cash receipt tab ignored exact invoice amount filter');
$voidCashFilters=invoice_management_filters(['status'=>'void','method'=>'cash']);
ob_start();render_invoice_cash_receipts($companyA,$voidCashFilters);$voidCashMarkup=(string)ob_get_clean();
integration_assert(!str_contains($voidCashMarkup,'CI-CASH-VISIBLE'),'Cash receipt tab ignored void-only status filter');
echo "PASS: cash document history, independent cash amounts and shared receipt filters.\n";

/* A valid revised invoice has an original cash receipt of 800 and refunds of 100. */
$netReportFilter=report_filters_default();$netReportFilter['invoice_number']='CI-REVISION';
$netReport=invoice_payment_report($companyA,$netReportFilter);
integration_assert(count($netReport['rows'])===1,'Refunded receipt report row missing');
$netReportRow=$netReport['rows'][0];
integration_assert((int)$netReportRow['amount']===800&&(int)$netReportRow['refunded_amount']===100&&(int)$netReportRow['net_amount']===700,'Receipt row gross/refund/net mismatch');
integration_assert((int)$netReport['summary']['cash_paid']===700,'Receipt summary does not equal retained cash');
[$netHeaders,$netDetails]=dashboard_detail($companyA,'cash_month',$cashDay,substr($cashDay,0,7).'-01');
$revisionDetails=array_values(array_filter($netDetails,static fn($row)=>$row[0]===display_financial_reference('CI-REVISION')));
integration_assert(count($revisionDetails)===1&&$revisionDetails[0][5]===money(700),'Monthly cash detail must show retained amount after refund');
echo "PASS: dashboard cash drill-down and receipt report gross/refund/net amounts agree.\n";

// Branch catalogs start as independent copies of the legacy company catalog.
$rootBranch=(int)query('SELECT id FROM branches WHERE company_id=? AND is_default=1',[$companyA])->fetchColumn();
$secondBranch=insert_fixture("INSERT INTO branches(company_id,branch_number,branch_code,name,is_active) VALUES(?,2,'002','CI second branch',1)",[$companyA]);
apply_sql_fixture($root.'/database/migrations/061_branch_service_rates.sql');
integration_assert(branch_service_rates_ready(),'Branch catalog migration did not install');
$clonedService=(int)query('SELECT id FROM services WHERE company_id=? AND branch_id=? AND catalog_key=?',[$companyA,$secondBranch,$tariffService])->fetchColumn();
integration_assert($clonedService>0&&$clonedService!==$tariffService,'Legacy service was not copied into the second branch');
integration_assert((int)effective_service_rows($companyA,date('Y-m-d'),[$clonedService],$secondBranch)[0]['price']===500,'Migrated current rate changed');
integration_assert((int)effective_service_rows($companyA,$futureDate,[$clonedService],$secondBranch)[0]['price']===750,'Migrated future rate history changed');
$_SESSION['user']=['id'=>$managerA,'company_id'=>$companyA,'full_name'=>'CI manager','role'=>'company_admin'];
$targetOnly=insert_fixture('INSERT INTO services(company_id,branch_id,title,price) VALUES(?,?,?,?)',[$companyA,$secondBranch,'Target only',123]);
query('UPDATE services SET catalog_key=? WHERE id=?',[$targetOnly,$targetOnly]);
register_initial_service_rate($companyA,$targetOnly,$managerA,'Target only',123);
$freightSource=insert_fixture("INSERT INTO services(company_id,branch_id,driver_type,title,price) VALUES(?,?,'freight','CI freight source',321)",[$companyA,$rootBranch]);
query('UPDATE services SET catalog_key=? WHERE id=?',[$freightSource,$freightSource]);
register_initial_service_rate($companyA,$freightSource,$managerA,'CI freight source',321);
$freightTarget=insert_fixture("INSERT INTO services(company_id,branch_id,driver_type,title,price) VALUES(?,?,'freight','CI freight target',654)",[$companyA,$secondBranch]);
query('UPDATE services SET catalog_key=? WHERE id=?',[$freightTarget,$freightTarget]);
register_initial_service_rate($companyA,$freightTarget,$managerA,'CI freight target',654);
db()->beginTransaction();
try{
    update_service_with_rates($companyA,$tariffService,'CI Branch Source',900,1,'','CI source tariff change',$managerA,$rootBranch);
    $copied=copy_branch_service_rates($companyA,$rootBranch,$secondBranch,$managerA);
    db()->commit();
}catch(Throwable $ex){db()->rollBack();throw $ex;}
integration_assert($copied>0,'Copy reported no active source services');
$copiedToday=effective_service_rows($companyA,date('Y-m-d'),[$clonedService],$secondBranch);
$copiedFuture=effective_service_rows($companyA,$futureDate,[$clonedService],$secondBranch);
integration_assert((int)$copiedToday[0]['price']===900&&$copiedToday[0]['title']==='CI Branch Source','Destination current tariff differs from source');
integration_assert((int)$copiedFuture[0]['price']===900,'Obsolete destination future schedule overrode copied rate');
integration_assert((int)query('SELECT is_active FROM services WHERE id=?',[$targetOnly])->fetchColumn()===0,'Target-only service stayed active after replacement');
integration_assert(effective_service_rows($companyA,date('Y-m-d'),[$tariffService],$secondBranch)===[],'Another branch service ID was accepted for invoice pricing');
integration_assert(effective_service_rows($companyB,date('Y-m-d'),[$clonedService],$secondBranch)===[],'Cross-tenant service leaked into branch quotation');
integration_assert((int)query('SELECT is_active FROM services WHERE id=?',[$freightTarget])->fetchColumn()===1,'Taxi copy deactivated freight catalog');
integration_assert((int)effective_service_rows($companyA,date('Y-m-d'),[$freightTarget],$secondBranch,'freight')[0]['price']===654,'Taxi copy changed freight price');
db()->beginTransaction();
try{$freightCopied=copy_branch_service_rates($companyA,$rootBranch,$secondBranch,$managerA,'freight');db()->commit();}catch(Throwable $ex){db()->rollBack();throw $ex;}
integration_assert($freightCopied===1,'Freight copy mixed service catalogs');
integration_assert((int)effective_service_rows($companyA,date('Y-m-d'),[$clonedService],$secondBranch)[0]['price']===900,'Freight copy changed taxi price');
integration_assert((int)query('SELECT is_active FROM services WHERE id=?',[$clonedService])->fetchColumn()===1,'Freight copy deactivated taxi catalog');
$freightClone=query("SELECT id FROM services WHERE company_id=? AND branch_id=? AND catalog_key=? AND driver_type='freight'",[$companyA,$secondBranch,$freightSource])->fetchColumn();
integration_assert($freightClone&&(int)effective_service_rows($companyA,date('Y-m-d'),[(int)$freightClone],$secondBranch,'freight')[0]['price']===321,'Freight copy lost catalog classification or rate');
echo "PASS: branch catalog migration, preserved history, current tariff copy, replacement and tenant isolation.\n";

$displayVisitor=insert_fixture("INSERT INTO appointment_visitors(company_id,branch_id,first_name,last_name) VALUES(?,?,'CI public','Visitor')",[$companyA,$branch]);
query('UPDATE appointments SET visitor_id=? WHERE id=? AND company_id=? AND branch_id=?',[$displayVisitor,$queueFirst['id'],$companyA,$branch]);
$displayInput=[['id'=>$queueFirst['id'],'number'=>'CI-1']];
$private=appointment_display_people($displayInput,$companyA,$branch);
integration_assert(!isset($private[0]['person'])&&!isset($private[0]['id']),'Public names must default off and hide IDs');
query('UPDATE appointment_branch_settings SET display_show_person=1 WHERE company_id=? AND branch_id=?',[$companyA,$branch]);
$shown=appointment_display_people($displayInput,$companyA,$branch);
integration_assert(($shown[0]['person']??'')==='CI public Visitor','Explicit branch name opt-in did not work');
$foreignNames=appointment_display_people($displayInput,$companyB,$branch);
integration_assert(!isset($foreignNames[0]['person'])&&!isset($foreignNames[0]['operator']),'Cross-company public name/staff disclosure');
integration_assert(($shown[0]['number']??'')==='۱','Display must hide internal service prefix');
integration_assert(!empty($shown[0]['operator']),'Scoped call history must identify the serving operator');
query('UPDATE appointment_branch_settings SET display_show_person=0 WHERE company_id=? AND branch_id=?',[$companyA,$branch]);
echo "PASS: public visitor names require branch opt-in and preserve tenant scope.\n";

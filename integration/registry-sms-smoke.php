<?php
declare(strict_types=1);
if(getenv('SODORYAR_INTEGRATION')!=='1'||getenv('DB_NAME')!=='sodoryar_integration_test'||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true)){fwrite(STDERR,"Disposable database required.\n");exit(2);}
putenv('SMS_WORKER_ENABLED=0');
putenv('SMS_ENCRYPTION_KEY='.base64_encode(str_repeat('T',32)));
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/localization.php';
require dirname(__DIR__).'/src/registry_import.php';
require dirname(__DIR__).'/src/sms_settings.php';
require dirname(__DIR__).'/src/sms_center.php';
require dirname(__DIR__).'/src/sms_center_page.php';
require dirname(__DIR__).'/src/sms_reminders.php';
require dirname(__DIR__).'/src/registry_reference.php';
require dirname(__DIR__).'/src/registry_mapping.php';
require dirname(__DIR__).'/src/registry_queue.php';
require dirname(__DIR__).'/src/registry_reversal.php';
require dirname(__DIR__).'/src/sms_documents.php';
require dirname(__DIR__).'/src/correspondence.php';
require dirname(__DIR__).'/src/correspondence_page.php';
require dirname(__DIR__).'/src/correspondence_rich.php';
require dirname(__DIR__).'/src/correspondence_organization.php';
require dirname(__DIR__).'/src/correspondence_files.php';
function smoke_assert(bool $v,string $msg):void{if(!$v)throw new RuntimeException($msg);}
function smoke_reject(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new LogicException('Expected rejection');}
function smoke_insert(string $sql,array $params):int{query($sql,$params);return (int)db()->lastInsertId();}
function smoke_code(string $prefix):string{$sum=0;for($i=0;$i<9;$i++)$sum+=(int)$prefix[$i]*(10-$i);$r=$sum%11;return $prefix.($r<2?$r:11-$r);}
function smoke_login(int $company,int $actor):void{
    $_SESSION['user']=['id'=>$actor,'company_id'=>$company,'role'=>'company_admin','full_name'=>'CI'];
    $_SESSION['auth_version']=1;$_SESSION['last_activity']=time();$_SESSION['regenerated_at']=time();
}
foreach([38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53] as $version){
    $path=glob(dirname(__DIR__).'/database/migrations/'.sprintf('%03d',$version).'_*.sql')[0];
    $raw=preg_replace('/^\s*--[^\n]*(?:\n|$)/m','',(string)file_get_contents($path));
    for($pass=0;$pass<2;$pass++)foreach(explode(';',$raw) as $sql){$sql=trim($sql);if($sql!==''){$statement=db()->query($sql);$statement->closeCursor();}}
}
smoke_assert(registry_import_ready()&&sms_queue_ready()&&sms_recovery_ready()&&registry_mapping_staging_ready(),'New migrations are not ready');
$tag=bin2hex(random_bytes(5));
$a=smoke_insert('INSERT INTO companies(name,slug) VALUES(?,?)',['Registry CI A','registry-a-'.$tag]);
$b=smoke_insert('INSERT INTO companies(name,slug) VALUES(?,?)',['Registry CI B','registry-b-'.$tag]);
$pass=password_hash('CI-only-Long-Password!',PASSWORD_DEFAULT);
$ua=smoke_insert('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[$a,'registry-a-'.$tag,$pass,'CI A','company_admin']);
$ub=smoke_insert('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[$b,'registry-b-'.$tag,$pass,'CI B','company_admin']);
$code=smoke_code('009876543');
$code2=smoke_code('009876544');
smoke_assert(!query('SELECT id FROM global_drivers WHERE national_code=?',[$code])->fetchColumn(),'Fixture ID unexpectedly exists');
smoke_insert('INSERT INTO global_drivers(national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?)',[$code,'قدیم','آزمایشی','09111111111','خط قدیم']);
$customer=smoke_insert('INSERT INTO customers(company_id,national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?,?)',[$b,$code,'محلی','آزمایشی','09222222222','خط اختصاصی']);
smoke_login($a,$ua);
$input=[['کد ملی','نام','نام خانوادگی','شماره همراه','خط'],[$code,'جدید','آزمایشی','09333333333','خط مرجع']];
$p=registry_import_preview_rows($input,date('Y-m-d'),hash('sha256',$tag));$p['kind']='drivers';
$stageToken=bin2hex(random_bytes(24));$authVersion=(int)query('SELECT auth_version FROM users WHERE id=?',[$ua])->fetchColumn();
query("INSERT INTO registry_import_staging(stage_token,dataset,company_id,actor_id,actor_auth_version,reference_date,file_hash,file_extension,header_line,source_rows,header_json,preview_data,status,expires_at) VALUES(?,'drivers',?,?,?,?,?,'csv',1,1,'[]',?,'preview',DATE_ADD(NOW(),INTERVAL 15 MINUTE))",[$stageToken,$a,$ua,$authVersion,$p['reference'],$p['file_hash'],json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
$previewRef=['stage_token'=>$stageToken,'kind'=>'drivers','token'=>$p['token'],'context'=>$p['context'],'expires'=>$p['expires']];$_SESSION['registry_import_preview']=$previewRef;
$persisted=registry_mapping_preview_current($previewRef,'drivers');
smoke_assert($persisted&&$persisted['rows']===$p['rows'],'Persistent import preview could not be reloaded');
registry_mapping_preview_delete($persisted);unset($_SESSION['registry_import_preview']);
smoke_assert(!query('SELECT 1 FROM registry_import_staging WHERE stage_token=?',[$stageToken])->fetchColumn(),'Completed import preview staging was not removed');
$stageCsv="کد ملی,نام,نام خانوادگی,شماره همراه,خط\n".$code2.",آزمایشی,بانک,09333333334,خط دوم\n";$mappingToken=bin2hex(random_bytes(24));
query("INSERT INTO registry_import_staging(stage_token,dataset,company_id,actor_id,actor_auth_version,reference_date,file_hash,file_extension,header_line,source_rows,header_json,source_file,status,expires_at) VALUES(?,'drivers',?,?,?,?,?,'csv',1,1,?,?,'mapping',DATE_ADD(NOW(),INTERVAL 15 MINUTE))",[$mappingToken,$a,$ua,$authVersion,date('Y-m-d'),hash('sha256',$stageCsv),json_encode(['کد ملی','نام','نام خانوادگی','شماره همراه','خط'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$stageCsv]);
$_SESSION['registry_mapping_stage']=['stage_token'=>$mappingToken,'kind'=>'drivers','context'=>registry_import_context(),'token'=>bin2hex(random_bytes(24)),'expires'=>time()+900];
$mappingStage=registry_mapping_current('drivers');$streamed=iterator_to_array(registry_mapping_rows('drivers',$mappingStage,['national_code'=>'0','first_name'=>'1','last_name'=>'2','mobile'=>'3','line_area'=>'4']));
smoke_assert($mappingStage&&registry_import_parse($streamed)['rows'][$code2]['first_name']==='آزمایشی','Staged source file was not streamed back into the parser');
registry_mapping_cancel_current();
$id=registry_import_apply($p);
smoke_assert($id>0,'Import job missing');
smoke_assert(query('SELECT first_name FROM global_drivers WHERE national_code=?',[$code])->fetchColumn()==='جدید','Shared record not updated');
smoke_assert(query('SELECT first_name FROM customers WHERE id=? AND company_id=?',[$customer,$b])->fetchColumn()==='محلی','Company-owned customer overwritten');
smoke_assert((int)query('SELECT COUNT(*) FROM registry_import_changes WHERE job_id=?',[$id])->fetchColumn()===1,'Change audit missing');
smoke_reject(fn()=>registry_import_apply($p));
smoke_reject(fn()=>registry_import_check_version(query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=?',['drivers'])->fetch(),date('Y-m-d'),$p['file_hash'],$p['content_hash']));
smoke_login($b,$ub);
$r=sms_audience_customers($b,'lines',['خط اختصاصی']);
smoke_assert(isset($r['audience']['09333333333']),'Second company cannot read updated shared reference');
smoke_assert($r['audience']['09333333333']['line_name']==='خط اختصاصی','Reference import changed tenant line assignment');
// The central catalog must expose lines even when tenant assignments are stale or absent,
// without including a driver who only belongs to another tenant.
$code3=smoke_code('009876545');
smoke_insert('INSERT INTO global_drivers(national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?)',[$code3,'مرکزی','دیگر','09333333335','خط مرجع']);
smoke_insert('INSERT INTO customers(company_id,national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?,?)',[$a,$code3,'مرکزی','دیگر','09333333335','خط شرکت دیگر']);
$sharedKey='registry-line:'.hash('sha256','خط مرجع');
$catalog=sms_line_catalog($b);
smoke_assert(($catalog['shared'][$sharedKey]??null)==='خط مرجع'&&in_array('خط اختصاصی',$catalog['local'],true)&&!in_array('خط شرکت دیگر',$catalog['local'],true),'Shared line catalog or company isolation failed');
ob_start();sms_render_line_options($catalog,[$sharedKey]);$options=(string)ob_get_clean();
smoke_assert(str_contains($options,'value="'.$sharedKey.'" selected')&&str_contains($options,'خطوط اختصاصی شرکت'),'Line options did not preserve source/selection');
$central=sms_audience_customers($b,'lines',[$sharedKey]);
smoke_assert(count($central['audience'])===1&&($central['audience']['09333333333']['line_name']??null)==='خط مرجع','Central line failed to resolve linked recipients or leaked another tenant');
$combined=sms_audience_customers($b,'lines',['خط اختصاصی',$sharedKey]);
smoke_assert(count($combined['audience'])===1,'Selecting both line sources duplicated a recipient');
smoke_assert(!sms_audience_customers($b,'lines',['خط مرجع'])['audience'],'A legacy local filter broadened to registry recipients');
smoke_reject(fn()=>sms_audience_customers($b,'lines',['']));

final class SmokeMockProvider implements SodoryarSmsProvider {
    public function info(array $credentials):array{return ['ok'=>true,'line'=>'10001','credit_rial'=>'100000'];}
    public function send(array $credentials,string $mobile,string $message):array{return ['status'=>'unknown'];}
    public function status(array $credentials,string $providerId):array{return ['status'=>'unknown'];}
}
$mock=new SmokeMockProvider();
sms_settings_save($b,$ub,['username'=>'ci-b','password'=>'secret-b','enabled'=>'1','expected_line'=>'10001']);
smoke_assert(sms_settings_check($b,$mock),'Mock provider connection not recorded');
smoke_login($a,$ua);
sms_settings_save($a,$ua,['username'=>'ci-a','password'=>'secret-a','enabled'=>'1','expected_line'=>'10001']);
smoke_assert(sms_settings_check($a,$mock),'Mock provider connection not recorded for company A');
smoke_assert(sms_settings_secret($a)['credentials']['username']==='ci-a'&&sms_settings_secret($b)['credentials']['username']==='ci-b','Credential isolation failed');
$encrypted=query('SELECT secret_envelope FROM company_sms_settings WHERE company_id=?',[$a])->fetchColumn();
smoke_assert(!str_contains($encrypted,'secret-a'),'Plaintext stored');
smoke_reject(fn()=>sms_credentials_decrypt($b,$encrypted,sms_key_decode(config('SMS_ENCRYPTION_KEY'))));
$preview=sms_build_preview($a,$ua,['kind'=>'normal','audience_mode'=>'manual','numbers'=>"09123456789\n09123456789",'title'=>'CI mock campaign','body'=>'سلام {{company_name}}']);
$cid=sms_enqueue_preview($preview,$a,$ua);
smoke_assert(sms_enqueue_preview($preview,$a,$ua)===$cid,'Duplicate confirmation not idempotent');
smoke_assert((int)query('SELECT COUNT(*) FROM sms_queue WHERE campaign_id=? AND company_id=?',[$cid,$a])->fetchColumn()===1,'Duplicate queued recipient');
smoke_reject(fn()=>sms_enqueue_preview($preview,$b,$ub));
smoke_assert(sms_provider_lock_acquire(),'Could not acquire queue worker lock');
try{
    $claim=sms_worker_claim();
    smoke_assert(isset($claim['queue'])&&(int)$claim['queue']['campaign_id']===$cid&&$claim['credentials']['username']==='ci-a','Worker claimed wrong tenant');
    sms_worker_finish($claim['queue'],$mock->send($claim['credentials'],$claim['queue']['mobile'],$claim['queue']['message']));
    smoke_assert(query('SELECT status FROM sms_queue WHERE campaign_id=?',[$cid])->fetchColumn()==='unknown','Ambiguous mock result did not become unknown');
    smoke_assert(sms_worker_claim()===null,'Ambiguous send was requeued');
}finally{sms_provider_lock_release();}
$beforeSend=sms_build_preview($a,$ua,['kind'=>'normal','audience_mode'=>'manual','numbers'=>'09122223333','title'=>'CI preflight retry','body'=>'No provider request']);
$beforeSendId=sms_enqueue_preview($beforeSend,$a,$ua);
query("UPDATE sms_queue SET status='processing',started_at=NOW() WHERE campaign_id=?",[$beforeSendId]);
$beforeSendQueue=query('SELECT q.*,c.actor_id,c.kind,c.audience_mode,c.requires_schedule,c.settings_revision,c.recipient_count FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id WHERE q.campaign_id=?',[$beforeSendId])->fetch();
sms_worker_finish($beforeSendQueue,['status'=>'failed','failure_stage'=>'preflight']);
smoke_assert(query('SELECT failure_stage FROM sms_queue WHERE campaign_id=?',[$beforeSendId])->fetchColumn()==='preflight','Preflight failure was not classified');
smoke_assert(sms_retry_preflight_campaign($a,$ua,$beforeSendId)===1,'Definitive preflight failure was not made retryable');
smoke_assert(query('SELECT status FROM sms_queue WHERE campaign_id=?',[$beforeSendId])->fetchColumn()==='queued','Preflight retry did not return to queue');
sms_cancel_campaign($a,$ua,$beforeSendId);
$providerRejected=sms_build_preview($a,$ua,['kind'=>'normal','audience_mode'=>'manual','numbers'=>'09122223334','title'=>'CI provider rejection','body'=>'No provider request']);
$providerRejectedId=sms_enqueue_preview($providerRejected,$a,$ua);
query("UPDATE sms_queue SET status='processing',started_at=NOW(),send_attempted_at=NOW() WHERE campaign_id=?",[$providerRejectedId]);
$rejectedQueue=query('SELECT q.*,c.actor_id,c.kind,c.audience_mode,c.requires_schedule,c.settings_revision,c.recipient_count FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id WHERE q.campaign_id=?',[$providerRejectedId])->fetch();
sms_worker_finish($rejectedQueue,['status'=>'failed','send_attempted'=>true]);
smoke_assert(query('SELECT failure_stage FROM sms_queue WHERE campaign_id=?',[$providerRejectedId])->fetchColumn()==='provider_rejected','Provider rejection stage was not recorded');
smoke_assert(sms_retry_preflight_campaign($a,$ua,$providerRejectedId)===0,'Provider-submitted message was offered for retry');
echo "Registry two-tenant isolation, idempotency, migration re-run and mocked SMS queue integration passed.\n";

smoke_login($a,$ua);
$doc=registry_reference_parse('taxi_license',[['کد ملی','شماره مدرک','تاریخ انقضا'],[$code,'CI-123','2025-01-01']]);
$state=query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=?',['taxi_license'])->fetch();
$old=registry_reference_existing('taxi_license',$doc['rows']);
$doc+=['kind'=>'taxi_license','context'=>registry_import_context(),'reference'=>date('Y-m-d'),'file_hash'=>hash('sha256',$tag.'doc'),'state'=>$state,'snapshot'=>hash('sha256',json_encode($old,JSON_THROW_ON_ERROR)),'expires'=>time()+60];
smoke_assert(registry_reference_apply($doc)>0,'Document import failed');
smoke_login($b,$ub);
$samePhone='09333333333';
smoke_insert('INSERT INTO global_drivers(national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?)',[$code2,'دوم','آزمایشی',$samePhone,'خط اختصاصی']);
smoke_insert('INSERT INTO customers(company_id,national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?,?)',[$b,$code2,'محلی دوم','آزمایشی',$samePhone,'خط اختصاصی']);
query("INSERT INTO registry_reference_records(dataset,identity_key,national_code,plate,document_number,expiry_date,expiry_quality,reference_date) VALUES('taxi_license',?,?,?,'CI-456','2025-01-01','valid',?)",[$code2,$code2,'22ب456-78',date('Y-m-d')]);
$centralDoc=sms_audience_documents($b,'taxi_license',['document_status'=>'expired','lines'=>[$sharedKey]]);
smoke_assert(count($centralDoc['audience'])===1&&($centralDoc['audience'][$samePhone]['national_code']??null)===$code&&$centralDoc['audience'][$samePhone]['line_name']==='خط مرجع','Document recipient filter did not use the chosen central line');
$aud=sms_audience_documents($b,'taxi_license',['document_status'=>'expired']);
smoke_assert(!empty($aud['selection_required'])&&count($aud['groups'][$samePhone])===2,'Shared mobile with two documents did not produce explicit choices');
$selectedKey=null;foreach($aud['groups'][$samePhone] as $choice=>$candidate)if($candidate['national_code']===$code)$selectedKey=$choice;
smoke_assert(is_string($selectedKey),'Requested document choice is missing');
$selected=sms_audience_documents($b,'taxi_license',['document_status'=>'expired','document_choice'=>[$samePhone=>$selectedKey]]);
smoke_assert(isset($selected['audience'][$samePhone])&&$selected['audience'][$samePhone]['document_guard']['national_code']===$code,'Explicit document choice selected the wrong driver');
$docPreview=sms_build_preview($b,$ub,['kind'=>'taxi_license','document_status'=>'expired','document_choice'=>[$samePhone=>$selectedKey],'title'=>'CI document choice','body'=>'{{document_number}}']);
smoke_assert(count($docPreview['recipients'])===1&&$docPreview['recipients'][0]['message']==='CI-123','Document choice was not preserved in the personalized preview');
$guard=['company_id'=>$b,'mobile'=>$samePhone,'document_guard'=>json_encode($selected['audience'][$samePhone]['document_guard'],JSON_THROW_ON_ERROR)];
smoke_assert(sms_document_guard_current($guard),'Current document guard failed');
query("UPDATE registry_reference_records SET expiry_date='2099-01-01' WHERE dataset='taxi_license' AND identity_key=?",[$code]);
smoke_assert(!sms_document_guard_current($guard),'Renewed document must invalidate send');
correspondence_registry_save('c:'.$b,$ub,['desk_user_id'=>$ub,'prefix'=>'CIB']);
smoke_login($a,$ua);
correspondence_registry_save('c:'.$a,$ua,['desk_user_id'=>$ua,'prefix'=>'CIA']);
$letter=correspondence_save('c:'.$a,$ua,['subject'=>'Tenant test','body'=>'Official text','to'=>['s:c:'.$b]]);
smoke_reject(fn()=>correspondence_get($letter,'c:'.$b,$ub));
correspondence_transition('c:'.$a,$ua,$letter,'submit',[]);
correspondence_transition('c:'.$a,$ua,$letter,'issue',[]);
smoke_assert(correspondence_get($letter,'c:'.$a,$ua)['status']==='issued','Letter issue failed');
smoke_login($b,$ub);
smoke_assert(correspondence_get($letter,'c:'.$b,$ub)['status']==='issued','External desk did not receive letter');
smoke_reject(fn()=>correspondence_save('c:'.$b,$ub,['id'=>$letter,'subject'=>'Changed','body'=>'Changed']));
correspondence_transition('c:'.$b,$ub,$letter,'note',['note'=>'Private B note']);
smoke_assert((int)query("SELECT COUNT(*) FROM correspondence_events WHERE correspondence_id=? AND (visibility='shared' OR scope_key=?) AND detail='Private B note'",[$letter,'c:'.$a])->fetchColumn()===0,'Internal note leaked to sender scope');
correspondence_transition('c:'.$b,$ub,$letter,'trash',[]);
smoke_assert(correspondence_get($letter,'c:'.$a,$ua)['deleted_at']===null,'Recipient trash removed sender copy');
smoke_assert(str_starts_with(correspondence_docx_bytes(['سلام','<test>']),'PK'),'DOCX export failed');
echo "Document renewal guard and two-tenant correspondence workflow passed.\n";

$super=smoke_insert('INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(?,?,?,?,?)',[null,'registry-super-'.$tag,$pass,'CI Super','superadmin']);
$_SESSION['user']=['id'=>$super,'company_id'=>null,'role'=>'superadmin','full_name'=>'CI Super'];unset($_SESSION['selected_company']);
smoke_reject(fn()=>registry_reverse_latest('taxi_license',(int)query("SELECT last_job_id FROM registry_import_state WHERE dataset='taxi_license'")->fetchColumn(),'Document changed after import'));
smoke_assert(registry_reverse_latest('drivers',$id,'CI reversal')===1,'Driver rollback failed');
smoke_assert(query('SELECT first_name FROM global_drivers WHERE national_code=?',[$code])->fetchColumn()==='قدیم','Previous driver data not restored');
smoke_assert(query('SELECT first_name FROM customers WHERE id=? AND company_id=?',[$customer,$b])->fetchColumn()==='محلی','Rollback altered tenant data');
smoke_reject(fn()=>registry_reverse_latest('drivers',$id,'Second rollback'));
echo "Audited import reversal passed.\n";

smoke_login($b,$ub);
$template=smoke_insert('INSERT INTO sms_templates(company_id,title,body,created_by) VALUES(?,?,?,?)',[$b,'CI reminder','سلام {{driver_name}} - {{expiry_date}}',$ub]);
$input=['kind'=>'taxi_license','days_before'=>'7','send_time'=>'00:00','daily_limit'=>'10','template_id'=>$template];
// A disabled reminder may store a central line key; legacy reminder filters remain local.
$centralRuleKey='registry-line:'.hash('sha256','خط قدیم');
$input['lines']=[$centralRuleKey];
sms_reminder_save($b,$ub,$input);
smoke_assert(json_decode((string)query('SELECT line_filter FROM sms_reminder_rules WHERE company_id=? ORDER BY id DESC LIMIT 1',[$b])->fetchColumn(),true)===[$centralRuleKey],'Reminder did not preserve shared line selection');
$rule=(int)query('SELECT id FROM sms_reminder_rules WHERE company_id=? ORDER BY id DESC LIMIT 1',[$b])->fetchColumn();
smoke_assert((int)query('SELECT enabled FROM sms_reminder_rules WHERE id=?',[$rule])->fetchColumn()===0,'Reminder not disabled by default');
$input+=['rule_id'=>$rule,'enabled'=>'1'];
smoke_reject(fn()=>sms_reminder_save($b,$ub,$input));
$input['confirm_enable']='1';sms_reminder_save($b,$ub,$input);
$now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran'));
$target=sms_reminder_target_date($now->format('Y-m-d'),7);
query("UPDATE registry_reference_records SET expiry_date=? WHERE dataset='taxi_license' AND identity_key=?",[$target,$code]);
smoke_assert(sms_reminder_enqueue_rule($rule,$now)===1,'Reminder did not enqueue');
smoke_assert(sms_reminder_enqueue_rule($rule,$now)===0,'Reminder occurrence not idempotent');
$q=query("SELECT q.* FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id WHERE q.company_id=? AND c.audience_mode='reminder' ORDER BY q.id DESC LIMIT 1",[$b])->fetch();
smoke_assert($q&&sms_reminder_guard_current($q),'Reminder guard rejected current rule');
sms_reminder_disable($b,$rule);
smoke_assert(!sms_reminder_guard_current($q),'Disabled reminder still sendable');
echo "Opt-in automatic reminder, occurrence idempotency and cancellation guard passed.\n";

smoke_login($a,$ua);
correspondence_org_save('c:'.$a,['name'=>'CI unit','manager_id'=>$ua],'save_unit');
$unit=(int)query('SELECT id FROM organization_units WHERE scope_key=? AND name=?',['c:'.$a,'CI unit'])->fetchColumn();
smoke_assert($unit>0,'Organization unit not created');
smoke_reject(fn()=>correspondence_org_save('c:'.$a,['unit_id'=>$unit,'name'=>'CI unit','parent_id'=>$unit],'save_unit'));
smoke_reject(fn()=>correspondence_org_save('c:'.$a,['user_id'=>$ub,'unit_id'=>$unit,'title'=>'Invalid'],'save_position'));
correspondence_org_save('c:'.$a,['user_id'=>$ua,'unit_id'=>$unit,'title'=>'Manager'],'save_position');
smoke_assert((int)query('SELECT COUNT(*) FROM organization_positions WHERE scope_key=?',['c:'.$a])->fetchColumn()===1,'Position not recorded');
smoke_assert((int)correspondence_summary('c:'.$a,$ua)['sent']>=1,'Mailbox summary inaccurate');
echo "Organization hierarchy, cross-tenant position rejection and mailbox summary passed.\n";

smoke_login($a,$ua);
$vin='1HGCM82633A004352';
$p=registry_reference_parse('vehicles',[['کد ملی','VIN','پلاک خودرو'],[$code,$vin,'12ب345-67']]);
$state=query("SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset='vehicles'")->fetch();
$p+=['kind'=>'vehicles','context'=>registry_import_context(),'reference'=>date('Y-m-d'),'file_hash'=>hash('sha256',$tag.'queue'),'state'=>$state,'snapshot'=>hash('sha256',json_encode([],JSON_THROW_ON_ERROR)),'counts'=>['new'=>1,'updated'=>0,'unchanged'=>0],'expires'=>time()+60,'token'=>bin2hex(random_bytes(24))];
$qid=registry_queue_submit('vehicles',$p);
smoke_assert(registry_queue_submit('vehicles',$p)===$qid,'Queue submission not idempotent');
smoke_assert(!query("SELECT 1 FROM registry_reference_records WHERE dataset='vehicles' AND identity_key=?",[$vin])->fetchColumn(),'Queue submission wrote reference early');
smoke_assert((int)query('SELECT processed_count FROM registry_import_queue WHERE id=?',[$qid])->fetchColumn()===0,'Queue progress did not start at zero');
smoke_assert((int)query('SELECT total_count FROM registry_import_queue WHERE id=?',[$qid])->fetchColumn()===1,'Queue progress total is incorrect');
smoke_assert(registry_queue_process_one(),'Queue did not process');
smoke_assert(query('SELECT status FROM registry_import_queue WHERE id=?',[$qid])->fetchColumn()==='completed','Queue completion not recorded');
smoke_assert((int)query('SELECT processed_count FROM registry_import_queue WHERE id=?',[$qid])->fetchColumn()===1,'Queue completion progress is not truthful');
smoke_assert((bool)query("SELECT 1 FROM registry_reference_records WHERE dataset='vehicles' AND identity_key=?",[$vin])->fetchColumn(),'Queued reference missing');
smoke_assert(query('SELECT payload FROM registry_import_queue WHERE id=?',[$qid])->fetchColumn()===null,'Queue retained sensitive payload');
echo "Persistent import queue and atomic completion passed.\n";

smoke_login($b,$ub);
smoke_assert(count(correspondence_notice_rows('c:'.$b,$ub))===0,'Trashed recipient letter still in notifications');
correspondence_transition('c:'.$b,$ub,$letter,'restore',[]);
smoke_assert(count(correspondence_notice_rows('c:'.$b,$ub))>=1,'Recipient notification missing');
smoke_login($a,$ua);
$richLetter=correspondence_save('c:'.$a,$ua,['subject'=>'Rich test','body'=>'test','body_html'=>'<p><b>سلام</b><script>alert(1)</script></p>','to'=>['s:c:'.$b]]);
smoke_assert(correspondence_rich_html(correspondence_get($richLetter,'c:'.$a,$ua))==='<p><b>سلام</b></p>','Rich HTML sanitation failed');
correspondence_transition('c:'.$a,$ua,$richLetter,'submit',[]);
correspondence_transition('c:'.$a,$ua,$richLetter,'withdraw',[]);
smoke_assert(correspondence_get($richLetter,'c:'.$a,$ua)['status']==='draft','Withdraw did not return draft');
echo "Rich content, notification scope and withdrawal passed.\n";

smoke_login($b,$ub);
$reminderPhone=(string)query("SELECT q.mobile FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id WHERE q.company_id=? AND c.audience_mode='reminder' ORDER BY q.id DESC LIMIT 1",[$b])->fetchColumn();
$recent=sms_document_recent_phones($b,'taxi_license',[$reminderPhone],date('Y-m-d H:i:s',time()-86400),true);
smoke_assert($reminderPhone!==''&&isset($recent[$reminderPhone]),'Pending reminder excluded from interval guard');
smoke_assert(!sms_document_recent_phones($a,'taxi_license',[$reminderPhone],null,true),'Reminder history leaked across tenant');
echo "Reminder interval and tenant-scoped history passed.\n";

smoke_login($a,$ua);
$sheet=[['کد ملی','VIN','شماره مدرک','تاریخ انقضا']];
for($i=0;$i<251;$i++)$sheet[]=[$code,'1HGCM82633A'.str_pad((string)(100000+$i),6,'0',STR_PAD_LEFT),'CI-'.$i,'2090-01-01'];
$bulk=registry_reference_parse('inspection',$sheet);
$state=query("SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset='inspection'")->fetch();
$bulk+=['kind'=>'inspection','context'=>registry_import_context(),'reference'=>date('Y-m-d'),'file_hash'=>hash('sha256',$tag.'bulk'),'state'=>$state,'snapshot'=>hash('sha256',json_encode([],JSON_THROW_ON_ERROR)),'expires'=>time()+60];
$bulkId=registry_reference_apply($bulk);
smoke_assert((int)query('SELECT COUNT(*) FROM registry_reference_changes WHERE job_id=?',[$bulkId])->fetchColumn()===251,'Bulk import audit lost rows');
smoke_assert((int)query("SELECT COUNT(*) FROM registry_reference_records WHERE dataset='inspection' AND national_code=?",[$code])->fetchColumn()===251,'Bulk insert lost rows');
echo "Multi-batch reference import passed.\n";

smoke_login($a,$ua);
correspondence_archive_manage('c:'.$a,$ua,'archive_folder',['folder_name'=>'CI formal archive']);
$folder=(int)query('SELECT id FROM correspondence_archive_folders WHERE scope_key=? AND name=?',['c:'.$a,'CI formal archive'])->fetchColumn();
correspondence_archive_manage('c:'.$a,$ua,'archive_organization',['id'=>$letter,'folder_id'=>$folder]);
smoke_assert((int)query('SELECT COUNT(*) FROM correspondence_archive_entries WHERE scope_key=? AND correspondence_id=?',['c:'.$a,$letter])->fetchColumn()===1,'Organization archive not saved');
smoke_login($b,$ub);
smoke_reject(fn()=>correspondence_archive_manage('c:'.$b,$ub,'archive_organization',['id'=>$letter,'folder_id'=>$folder]));
smoke_login($a,$ua);
$v=correspondence_verification(correspondence_get($letter,'c:'.$a,$ua));
$_GET['number']=$v['number'];smoke_assert(correspondence_verify_lookup('c:'.$a,$ua,$v['code'])['status']==='issued','Authenticity lookup failed');
correspondence_transition('c:'.$a,$ua,$letter,'void',['reason'=>'CI void']);
smoke_assert(correspondence_verify_lookup('c:'.$a,$ua,$v['code'])['status']==='voided','Authenticity must reflect void status');
unset($_GET['number']);
echo "Scoped archive and authenticity with void status passed.\n";

smoke_login($b,$ub);
sms_budget_save($b,$ub,['budget_enabled'=>'1','confirm_rial'=>'1','segment_ceiling_rial'=>'۱۰۰۰','daily_ceiling_rial'=>'۱۰۰۰۰']);
smoke_assert(sms_budget_estimate($b,2)===2000,'Budget estimate incorrect');
smoke_reject(fn()=>sms_budget_check($b,100,date('Y-m-d H:i:s'),sms_settings_public($b)));
smoke_assert(sms_budget_get($a)===null,'Budget leaked across tenants');
echo "Tenant SMS budget and estimated cost ceiling passed.\n";

$budgetNow=new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran'));
query('UPDATE company_sms_settings SET credit_rial=0 WHERE company_id=?',[$b]);
smoke_assert(sms_budget_capacity($b,$budgetNow->format('Y-m-d H:i:s'),sms_settings_public($b))===0,'Zero credit permits reminder reservation');
unset($input['lines']);
$input['confirm_enable']='1';$input['rule_id']=$rule;sms_reminder_save($b,$ub,$input);
smoke_assert((int)query('SELECT enabled FROM sms_reminder_rules WHERE id=?',[$rule])->fetchColumn()===1,'Budget test requires enabled reminder');
$freshCode=smoke_code('008765432');
smoke_insert('INSERT INTO customers(company_id,national_code,first_name,last_name,mobile,line_area) VALUES(?,?,?,?,?,?)',[$b,$freshCode,'CI','Budget','09344444444','Budget test']);
$freshDate=sms_reminder_target_date($budgetNow->format('Y-m-d'),7);
query("INSERT INTO registry_reference_records(dataset,identity_key,national_code,expiry_date,expiry_quality,reference_date) VALUES('taxi_license',?,?,?,'valid',?)",[$freshCode,$freshCode,$freshDate,$budgetNow->format('Y-m-d')]);
$occBefore=(int)query('SELECT COUNT(*) FROM sms_reminder_occurrences WHERE rule_id=?',[$rule])->fetchColumn();
smoke_assert(sms_reminder_enqueue_rule($rule,$budgetNow)===0,'Budget-blocked reminder queued');
smoke_assert((int)query('SELECT COUNT(*) FROM sms_reminder_occurrences WHERE rule_id=?',[$rule])->fetchColumn()===$occBefore,'Budget rejection consumed reminder occurrence');
query('UPDATE company_sms_settings SET credit_rial=1000000 WHERE company_id=?',[$b]);
query('UPDATE company_sms_budget SET daily_ceiling_rial=1000000 WHERE company_id=?',[$b]);
smoke_assert(sms_reminder_enqueue_rule($rule,$budgetNow)===1,'Eligible reminder was not queued after credit restoration');
smoke_assert((int)query('SELECT COUNT(*) FROM sms_reminder_occurrences WHERE rule_id=? AND identity_key=?',[$rule,$freshCode])->fetchColumn()===1,'Restored budget lost eligible occurrence');
$retryReminder=query("SELECT q.*,c.actor_id,c.kind,c.audience_mode,c.requires_schedule,c.settings_revision,c.recipient_count FROM sms_queue q JOIN sms_campaigns c ON c.id=q.campaign_id WHERE q.company_id=? AND c.audience_mode='reminder' AND q.mobile='09344444444' ORDER BY q.id DESC LIMIT 1",[$b])->fetch();
smoke_assert($retryReminder!==false,'Restored reminder queue row missing');
query("UPDATE sms_queue SET status='processing',started_at=NOW() WHERE id=?",[$retryReminder['id']]);
sms_worker_finish($retryReminder,['status'=>'failed','failure_stage'=>'preflight']);
smoke_assert(query('SELECT send_state FROM sms_reminder_occurrences WHERE rule_id=? AND identity_key=?',[$rule,$freshCode])->fetchColumn()==='retryable','Preflight failure incorrectly completed reminder occurrence');
smoke_assert(sms_retry_preflight_campaign($b,$ub,(int)$retryReminder['campaign_id'])===1,'Reminder preflight failure could not be retried');
smoke_assert(query('SELECT send_state FROM sms_reminder_occurrences WHERE rule_id=? AND identity_key=?',[$rule,$freshCode])->fetchColumn()==='queued','Reminder occurrence did not return to queued state');
sms_cancel_campaign($b,$ub,(int)$retryReminder['campaign_id']);
smoke_assert(query('SELECT send_state FROM sms_reminder_occurrences WHERE rule_id=? AND identity_key=?',[$rule,$freshCode])->fetchColumn()==='cancelled','Cancelled reminder occurrence was not marked cancelled');
echo "Automatic reminder budget and reservation guard passed.\n";

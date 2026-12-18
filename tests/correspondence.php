<?php
declare(strict_types=1);
require __DIR__.'/../src/registry_import.php';
require __DIR__.'/../src/localization.php';
require __DIR__.'/../src/correspondence.php';
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
check(correspondence_scope_company('global')===null,'global scope');
check(correspondence_scope_company('c:42')===42,'company scope');
foreach(['c:0','c:-1','c:1 OR 1=1','company:1'] as $v){$failed=false;try{correspondence_scope_company($v);}catch(RuntimeException){$failed=true;}check($failed,'invalid scope rejected');}
check(correspondence_date('2028-02-29')==='2028-02-29','leap date');
$failed=false;try{correspondence_date('2026-02-29');}catch(RuntimeException){$failed=true;}check($failed,'invalid date');
check(correspondence_date('')===null,'missing date');
check(correspondence_text(' نامه ',20)==='نامه','trim text');
check(str_contains(correspondence_access_sql(),'m.scope_key=? AND m.user_id=?'),'explicit mailbox scope');
echo "Correspondence validation tests passed\n";

$filters=correspondence_filter_values(['date_from'=>'2026-12-01','date_to'=>'2026-12-20','page_no'=>'۲','record_id'=>'۱۲۳','sender_id'=>'۱۱','recipient_id'=>'۲۲','official_number'=>' CIA/۱۴۰۵ ','subject'=>'نامه فوری','text'=>'متن پیگیری','status'=>'issued','priority'=>'bad','read_state'=>'unread','attachment_state'=>'has']);
check($filters['page_no']===2&&$filters['record_id']==='123'&&$filters['sender_id']==='11'&&$filters['recipient_id']==='22'&&$filters['official_number']==='CIA/۱۴۰۵'&&$filters['subject']==='نامه فوری'&&$filters['text']==='متن پیگیری'&&$filters['status']==='issued'&&$filters['priority']===''&&$filters['read_state']==='unread'&&$filters['attachment_state']==='has','validated advanced filters');
$filters=correspondence_filter_values(['read_state'=>'all','attachment_state'=>'bad','record_id'=>'1 OR 1=1','sender_id'=>['invalid'],'recipient_id'=>['invalid'],'official_number'=>['invalid']]);
check($filters['read_state']===''&&$filters['attachment_state']===''&&$filters['record_id']===''&&$filters['sender_id']===''&&$filters['recipient_id']===''&&$filters['official_number']==='','unsupported filters are ignored');
$failed=false;try{correspondence_filter_values(['date_from'=>'2026-12-20','date_to'=>'2026-12-01']);}catch(RuntimeException){$failed=true;}check($failed,'invalid filter interval');

require_once __DIR__.'/../src/correspondence_organization.php';
$months=correspondence_jalali_months(new DateTimeImmutable('2026-03-21'));
check(count($months)===12&&$months[0]['month']==='1405/01'&&$months[0]['from']==='2026-03-21','Jalali dashboard month');
for($i=1;$i<12;$i++)check($months[$i]['to']===$months[$i-1]['from'],'Jalali contiguous month boundaries');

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

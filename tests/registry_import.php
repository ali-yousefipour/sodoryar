<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/registry_import.php';
function check(bool $v,string $message):void{if(!$v)throw new RuntimeException($message);}
function code(string $prefix):string{$s=0;for($i=0;$i<9;$i++)$s+=(int)$prefix[$i]*(10-$i);$r=$s%11;return $prefix.($r<2?$r:11-$r);}
$a=code('001234567');$b=code('002345678');
$h=['کد ملی','نام','نام خانوادگی','شماره تلفن همراه','خط'];
$r1=[$a,'علی','آزمایشی','۰۹۱۲۳۴۵۶۷۸۹','خط ۱'];$r2=[$b,'رضا','آزمایشی','',''];
$p=registry_import_parse([$h,$r1,$r2,['0000000000','الف','ب','','']]);
$q=registry_import_parse([$h,$r2,$r1]);
check($p['content_hash']===$q['content_hash'],'Content fingerprint must ignore order and invalid rows');
check($p['processed']===3 && count($p['errors'])===1,'Invalid row accounting');
check($p['rows'][$a]['mobile']==='09123456789','Persian digits');
$old=$p['rows'][$b];$old['mobile']='09111111111';$old['imported_at']='2026-12-16 00:00:00';
$plan=registry_import_plan($p['rows'],[$b=>$old]);
check($plan['new']===1 && $plan['unchanged']===1,'Blank cells must preserve existing data');
$bad=$r1;$bad[1]='متفاوت';
try{registry_import_parse([$h,$r1,$bad]);throw new LogicException('Conflict accepted');}catch(RuntimeException $e){}
check(!registry_import_valid_code('1111111111'),'Repeated national ID digits');
check(registry_import_mobile('+989123456789')==='09123456789','International mobile normalization');
echo "Registry import normalization, deterministic fingerprint and merge contracts passed.\n";

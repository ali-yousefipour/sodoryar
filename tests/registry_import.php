<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/registry_import.php';
function check(bool $v,string $message):void{if(!$v)throw new RuntimeException($message);}
function code(string $prefix):string{$s=0;for($i=0;$i<9;$i++)$s+=(int)$prefix[$i]*(10-$i);$r=$s%11;return $prefix.($r<2?$r:11-$r);}
$a=code('001234567');$b=code('002345678');
$h=['کد ملی','نام','نام خانوادگی','شماره تلفن همراه','خط'];
$r1=[$a,'علی','آزمایشی','۰۹۱۲۳۴۵۶۷۸۹','خط ۱'];$r2=[$b,'رضا','آزمایشی','',''];
check(registry_import_row_limit()===50000,'Default registry import limit must include central reports over 20,000 rows');
$p=registry_import_parse([$h,$r1,$r2,['0000000000','الف','ب','','']]);
$q=registry_import_parse([$h,$r2,$r1]);
check($p['content_hash']===$q['content_hash'],'Content fingerprint must ignore order and invalid rows');
check($p['processed']===3 && count($p['errors'])===1,'Invalid row accounting');
check($p['duplicate_count']===0,'No duplicate rows were reported');
check($p['rows'][$a]['mobile']==='09123456789','Persian digits');
$old=$p['rows'][$b];$old['mobile']='09111111111';$old['imported_at']='2026-12-16 00:00:00';
$plan=registry_import_plan($p['rows'],[$b=>$old]);
check($plan['new']===1 && $plan['unchanged']===1,'Blank cells must preserve existing data');
$bad=$r1;$bad[1]='متفاوت';
try{registry_import_parse([$h,$r1,$bad]);throw new LogicException('Conflict accepted');}catch(RuntimeException $e){}
check(!registry_import_valid_code('1111111111'),'Repeated national ID digits');
$dupes=registry_import_parse([$h,$r1,$r1]);
check($dupes['processed']===2&&$dupes['duplicate_count']===1&&$dupes['errors']===[],'Identical duplicate rows are counted separately from invalid rows');
check(registry_import_mobile('+989123456789')==='09123456789','International mobile normalization');
echo "Registry import normalization, deterministic fingerprint and merge contracts passed.\n";

check(registry_import_digits('٠١٢٣٤٥٦٧٨٩')==='0123456789','Arabic digit normalization');
check(registry_import_today()===(new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'),'Import reference date follows the current Tehran day');
check(str_contains(registry_import_upload_error(['error'=>UPLOAD_ERR_INI_SIZE]),'upload_max_filesize'),'Oversized uploads report the PHP host limit');
putenv('REGISTRY_IMPORT_MAX_ROWS=12000');
$xlsx=tempnam(sys_get_temp_dir(),'registry-ci-');
try{
    $z=new ZipArchive();check($z->open($xlsx,ZipArchive::OVERWRITE)===true,'XLSX fixture');
    $xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    for($i=1;$i<=10001;$i++)$xml.='<row r="'.$i.'"><c r="A'.$i.'" t="inlineStr"><is><t>ردیف</t></is></c><c r="B'.$i.'"><v>'.$i.'</v></c></row>';
    $z->addFromString('xl/worksheets/sheet1.xml',$xml.'</sheetData></worksheet>');$z->close();unset($xml);
    $count=0;foreach(registry_import_xlsx($xlsx) as $row){$count++;check($row[0]==='ردیف'&&$row[1]===$count,'Streaming row integrity');}
    check($count===10001,'Streaming 10001 rows');
    echo "Streaming OOXML 10001-row fixture passed.\n";
}finally{@unlink($xlsx);putenv('REGISTRY_IMPORT_MAX_ROWS');}

putenv('SODORYAR_INTEGRATION=1');putenv('REGISTRY_IMPORT_MAX_ROWS=50000');
$large=tempnam(sys_get_temp_dir(),'registry-50k-');
try{
    $z=new ZipArchive();check($z->open($large,ZipArchive::OVERWRITE)===true,'50k XLSX fixture');
    $xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    for($i=1;$i<=50001;$i++)$xml.='<row r="'.$i.'"><c r="A'.$i.'"><v>'.$i.'</v></c></row>';
    $z->addFromString('xl/worksheets/sheet1.xml',$xml.'</sheetData></worksheet>');$z->close();unset($xml);
    $count=0;foreach(registry_import_xlsx($large) as $_)$count++;
    check(registry_import_row_limit()===50000&&$count===50001,'Integration-only 50000 data-row streaming cap');
    echo "Streaming OOXML 50000-row integration fixture passed.\n";
}finally{@unlink($large);putenv('REGISTRY_IMPORT_MAX_ROWS');putenv('SODORYAR_INTEGRATION');}

$sparse=tempnam(sys_get_temp_dir(),'registry-sparse-');
try{
    $z=new ZipArchive();check($z->open($sparse,ZipArchive::OVERWRITE)===true,'Sparse XLSX fixture');
    $z->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="2"><c r="A2" t="inlineStr"><is><t>Header</t></is></c></row><row r="5"><c r="A5"><v>5</v></c></row></sheetData></worksheet>');$z->close();
    check(iterator_to_array(registry_import_xlsx($sparse))===[[],['Header'],[],[],[5]],'Sparse XLSX row coordinates');
}finally{@unlink($sparse);}

putenv('REGISTRY_IMPORT_MAX_ROWS=5000');
$overLimit=tempnam(sys_get_temp_dir(),'registry-row-limit-');
try{
    $z=new ZipArchive();check($z->open($overLimit,ZipArchive::OVERWRITE)===true,'Row limit XLSX fixture');
    $z->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>Header</v></c></row><row r="5002"><c r="A5002"><v>Value</v></c></row></sheetData></worksheet>');$z->close();
    try{iterator_to_array(registry_import_xlsx($overLimit));throw new LogicException('Over-limit XLSX row was accepted.');}
    catch(RuntimeException $e){check(str_contains($e->getMessage(),'سقف فعلی')&&!str_contains($e->getMessage(),'تکراری'),'XLSX row limit should be reported separately from row order errors.');}
}finally{@unlink($overLimit);putenv('REGISTRY_IMPORT_MAX_ROWS');}

$outOfOrder=tempnam(sys_get_temp_dir(),'registry-row-order-');
try{
    $z=new ZipArchive();check($z->open($outOfOrder,ZipArchive::OVERWRITE)===true,'Row order XLSX fixture');
    $z->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="2"><c r="A2"><v>Header</v></c></row><row r="1"><c r="A1"><v>Value</v></c></row></sheetData></worksheet>');$z->close();
    try{iterator_to_array(registry_import_xlsx($outOfOrder));throw new LogicException('Out-of-order XLSX rows were accepted.');}
    catch(RuntimeException $e){check(str_contains($e->getMessage(),'تکراری یا نامرتب'),'Out-of-order XLSX row should have a distinct diagnostic.');}
}finally{@unlink($outOfOrder);}

$formulaCached=tempnam(sys_get_temp_dir(),'registry-formula-cache-');
try{
    $z=new ZipArchive();check($z->open($formulaCached,ZipArchive::OVERWRITE)===true,'Cached formula XLSX fixture');
    $z->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Header</t></is></c><c r="B1" t="inlineStr"><is><t>Formula total</t></is></c></row><row r="2"><c r="A2" t="str"><f>CONCAT("safe","-value")</f><v>cached-value</v></c><c r="B2"><f>SUM(1,2)</f><v>3</v></c></row></sheetData></worksheet>');$z->close();
    check(iterator_to_array(registry_import_xlsx($formulaCached))===[['Header'],['cached-value']],'Cached values should be read without executing formulas and the rightmost formula column should be omitted.');
}finally{@unlink($formulaCached);}

$formulaMissing=tempnam(sys_get_temp_dir(),'registry-formula-missing-');
try{
    $z=new ZipArchive();check($z->open($formulaMissing,ZipArchive::OVERWRITE)===true,'Missing formula cache XLSX fixture');
    $z->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><v>Header</v></c><c r="B1"><v>Total</v></c></row><row r="2"><c r="A2"><f>1+1</f></c><c r="B2"><f>SUM(1,2)</f><v>3</v></c></row></sheetData></worksheet>');$z->close();
    try{iterator_to_array(registry_import_xlsx($formulaMissing));throw new LogicException('Formula without a cached value was accepted.');}
    catch(RuntimeException $e){check(str_contains($e->getMessage(),'مقدار ذخیره‌شده'),'Missing cached formula value needs a precise diagnostic.');}
}finally{@unlink($formulaMissing);}
$blankFormattedTail=tempnam(sys_get_temp_dir(),'registry-blank-tail-');
try{
    putenv('REGISTRY_IMPORT_MAX_ROWS=5000');
    $z=new ZipArchive();check($z->open($blankFormattedTail,ZipArchive::OVERWRITE)===true,'Blank trailing XLSX fixture');
    $z->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Header</t></is></c></row><row r="20002"><c r="H20002" s="1"/></row></sheetData></worksheet>');$z->close();
    check(iterator_to_array(registry_import_xlsx($blankFormattedTail))===[['Header']],'Blank styled rows beyond the data cap should not fail import.');
}finally{@unlink($blankFormattedTail);putenv('REGISTRY_IMPORT_MAX_ROWS');}

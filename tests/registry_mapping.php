<?php
declare(strict_types=1);
require __DIR__.'/../src/registry_import.php';
require __DIR__.'/../src/registry_reference.php';
require __DIR__.'/../src/registry_mapping.php';
$s=['header'=>['Family','Identifier','Given'],'rows'=>[['Test','0012345678','Name']]];
$r=iterator_to_array(registry_mapping_rows('drivers',$s,['national_code'=>'1','first_name'=>'2','last_name'=>'0']));
if($r!==[['national_code','first_name','last_name'],['0012345678','Name','Test']])throw new RuntimeException('Manual mapping failed');
$rejected=false;try{iterator_to_array(registry_mapping_rows('drivers',$s,['national_code'=>'1','first_name'=>'1','last_name'=>'0']));}catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Duplicate column mapping accepted');
if(registry_mapping_suggest('drivers',['کد ملی','نام','نام خانوادگی'])!==['national_code'=>0,'first_name'=>1,'last_name'=>2])throw new RuntimeException('Auto mapping failed');
echo "Manual and automatic import mapping passed.\n";

$s=['header'=>['Family','Identifier','Given'],'header_line'=>3,'rows'=>[[],['Test','invalid','Name']]];
$mapped=iterator_to_array(registry_mapping_rows('drivers',$s,['national_code'=>'1','first_name'=>'2','last_name'=>'0']));
if($mapped!==[[],[],['national_code','first_name','last_name'],['','',''],['invalid','Name','Test']])throw new RuntimeException('Original row coordinates lost');

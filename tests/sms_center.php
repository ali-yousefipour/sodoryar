<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/registry_import.php';
require dirname(__DIR__).'/src/sms_center.php';
function check_sms(bool $v,string $msg):void{if(!$v)throw new RuntimeException($msg);}
check_sms(sms_segment_info(str_repeat('A',160))['segments']===1,'160 GSM units');
check_sms(sms_segment_info(str_repeat('A',161))['segments']===2,'Concatenated GSM');
check_sms(sms_segment_info(str_repeat('^',80))['segments']===1,'Extended GSM septets');
check_sms(sms_segment_info(str_repeat('^',81))['segments']===2,'Extended GSM segmentation');
check_sms(sms_segment_info(str_repeat('ا',70))['segments']===1,'70 Unicode units');
check_sms(sms_segment_info(str_repeat('ا',71))['segments']===2,'Concatenated Unicode');
check_sms(sms_segment_info(str_repeat('😀',35))['units']===70,'Surrogate pairs counted');
check_sms(sms_render_template('سلام {{driver_name}}',['driver_name'=>'آزمایشی'])==='سلام آزمایشی','Template rendering');
try{sms_render_template('{{exec}}',['exec'=>'x']);throw new LogicException('Unknown variable accepted');}catch(RuntimeException $e){}
try{sms_render_template('{{driver_name}}',[]);throw new LogicException('Missing value accepted');}catch(RuntimeException $e){}
$r=sms_audience_manual("۰۹۱۲۳۴۵۶۷۸۹\n+989123456789\n123");
check_sms(count($r['audience'])===1&&count($r['errors'])===1,'Deduplicated valid numbers');
$r=sms_audience_sheet([['شماره همراه','نام','نام خانوادگی'],[9123456789,'الف','ب'],['09123456789','الف','ب']]);
check_sms(count($r['audience'])===1&&$r['audience']['09123456789']['driver_name']==='الف ب','Excel numeric cell and dedup');
echo "SMS segmentation, template rendering, audience normalization and Excel row contracts passed.\n";

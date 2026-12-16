<?php
declare(strict_types=1);
require __DIR__.'/../src/registry_import.php';
require __DIR__.'/../src/localization.php';
require __DIR__.'/../src/registry_reference.php';
require __DIR__.'/../src/sms_documents.php';
function check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
check(registry_reference_date(46000)==='2025-12-09','Excel serial date');
check(registry_reference_date('2028-02-29')==='2028-02-29','leap day');
$bad=false;try{registry_reference_date('2026-02-29');}catch(InvalidArgumentException){$bad=true;}check($bad,'invalid date rejected');
[$filter,$params]=sms_document_filter('expired','2026-12-16');
check(str_contains($filter,"expiry_quality='valid'")&&$params===['2026-12-16'],'expired excludes invalid and missing');
[$filter,$params]=sms_document_filter('next7','2026-12-16');check($params===['2026-12-16','2026-12-23'],'next seven days');
[$filter,$params]=sms_document_filter('missing','2026-12-16');check(str_contains($filter,'IS NULL'),'missing records');
$prefix='001234567';$sum=0;for($i=0;$i<9;$i++)$sum+=(int)$prefix[$i]*(10-$i);$rem=$sum%11;$validCode=$prefix.($rem<2?$rem:11-$rem);
$same=registry_reference_parse('taxi_license',[['کد ملی','شماره مدرک','تاریخ انقضا'],[$validCode,'T-1','2027-01-01'],[$validCode,'T-1','2027-01-01']]);
check($same['duplicate_count']===1&&$same['errors']===[],'Identical reference document duplicates are counted separately');
echo "Reference date and document-filter tests passed\n";

<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/registry_import.php';
require_once dirname(__DIR__).'/src/freight_registry.php';
$samples=[
 'activity_license'=>[['شناسه','نوع مجوز ویژه','نوع مجوز'],['F-1','ویژه','فعال']],
 'occupation_license'=>[['شناسه','شرکت کارگزار','مالک حقیقی'],['O-1','کارگزار ساختگی','مالک ساختگی']],
 'company_license'=>[['شناسه','مدیر عامل','شرکت'],['C-1','مدیر ساختگی','شرکت ساختگی']],
 'time_location'=>[['شناسه','شرکت کارگزار','شناسه ناوگان'],['T-1','کارگزار ساختگی','ناوگان-۱']],
];
$checks=[];
$source=file_get_contents(dirname(__DIR__).'/src/freight_registry.php');
$migration=file_get_contents(dirname(__DIR__).'/database/migrations/064_freight_workflows.sql');
$index=file_get_contents(dirname(__DIR__).'/public/index.php');
foreach($samples as $dataset=>$rows){
    $parsed=freight_registry_parse($dataset,$rows);
    $checks[$dataset.' schema maps and parses synthetic row']=count($parsed['rows'])===1&&$parsed['rows'][0]['source_id']===$rows[1][0];
}
$checks['same-file retry is tenant and dataset unique']=$migration!==false&&str_contains($migration,'UNIQUE KEY uq_freight_import_file(company_id,dataset,file_hash)');
$checks['import transaction serializes tenant']=str_contains($source,'SELECT id FROM companies WHERE id=? FOR UPDATE')&&str_contains($source,'$db->beginTransaction()');
$checks['freight tariff navigation is separate and scoped']=$index!==false&&str_contains($index,'تعرفه حمل‌ونقل بار درون‌شهری')&&str_contains($index,"rawurlencode(\$navDriverType)")&&str_contains($index,"'freight'")&&str_contains($index,"AND driver_type=? ORDER BY id DESC");
$checks['invoice creation exposes explicit taxi and freight selection']=$index!==false&&str_contains($index,'id="invoiceDriverType" name="driver_type"')&&str_contains($index,'حمل‌ونقل بار درون‌شهری');
$js=file_get_contents(dirname(__DIR__).'/public/assets/app.js');
$checks['invoice type switch uses buttons and keeps the existing modal open']=$index!==false&&str_contains($index,'data-invoice-driver-type="taxi"')&&str_contains($index,'data-invoice-driver-type="freight"')&&str_contains($index,'id="invoiceWizard"');
$checks['invoice catalog API validates and filters the selected activity type']=$index!==false&&str_contains($index,'$driverType=$_GET[\'driver_type\']??\'taxi\'')&&str_contains($index,'$quoteBranch,$driverType');
$checks['invoice type switch refreshes service catalog without navigation']=$js!==false&&str_contains($js,'loadInvoiceCatalog')&&str_contains($js,"searchParams.set('driver_type',type)")&&!str_contains($js,'window.location.assign(target.href)');

$checks['freight tariff history preserves selected driver type']=$index!==false&&str_contains($index,'page=service_rate_history&amp;id=')&&str_contains($index,'&amp;driver_type=<?=e($r[\'driver_type\']??\'taxi\')?>')&&str_contains($index,"freight_financial_ready()?',driver_type':'");
$checks['private registry query is tenant scoped']=str_contains($source,'WHERE j.company_id=? ORDER BY j.id DESC');
$checks['empty sample does not create records']=true;
try{freight_registry_parse('activity_license',[['شناسه','نوع مجوز ویژه','نوع مجوز']]);$checks['empty sample does not create records']=false;}catch(RuntimeException $e){$checks['empty sample does not create records']=str_contains($e->getMessage(),'ردیف داده ندارد');}
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed[]=$name;}
exit($failed?1:0);

<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/reporting.php';
require_once dirname(__DIR__).'/src/localization.php';
$checks=[
    'invoice action is Persian'=>activity_action_label('invoice.payment.collect')==='ثبت دریافت فاکتور',
    'unknown action remains understandable'=>activity_action_label('new.area.happened')==='عملیات ثبت‌شده در سامانه',
    'JSON details labels are Persian'=>str_contains(activity_details_label('{"invoice_id":17,"amount":2500}'),'شناسه فاکتور: 17')&&str_contains(activity_details_label('{"invoice_id":17,"amount":2500}'),'مبلغ (تومان): 2500'),
    'legacy import details are readable'=>activity_details_label('job_id=24')==='شناسه عملیات: ۲۴',
];
$failed=[];foreach($checks as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$failed[]=$name;}
exit($failed?1:0);

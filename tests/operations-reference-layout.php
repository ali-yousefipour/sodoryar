<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$page=(string)file_get_contents($root.'/src/correspondence_page.php');
$cursor=strpos($page,"\$navGroups=[''=>[");
if($cursor===false)throw new RuntimeException('Navito primary navigation group missing.');
$items=[
    "'inbox'=>['کارتابل'",
    "'actions'=>['در دست اقدام'",
    "'followup'=>['پیگیری'",
    "\$navGroups['']['new']",
    "\$navGroups['']['new_message']",
    "'drafts'=>['پیش‌نویس'",
    "'sent'=>['نامه‌های ارسالی'",
    "'search'=>['جست‌وجو'",
    "'archive'=>['بایگانی'",
    "'trash'=>['نامه‌های حذف‌شده'",
    "'attachment_templates'=>['الگوهای پیوست'",
    "\$navGroups['']['login_history']",
];
foreach($items as $item){$position=strpos($page,$item,$cursor);if($position===false)throw new RuntimeException('Navito item missing or out of order: '.$item);$cursor=$position+strlen($item);}
foreach([
    'function correspondence_attachment_templates_render(string $scope):void',
    'function correspondence_login_history_render(string $scope):void',
    "require_permission('activity.view')",
    "l.company_id IS NULL",
    "l.action='login'",
] as $fragment)if(!str_contains($page,$fragment))throw new RuntimeException('Correspondence audit view contract missing: '.$fragment);

$files=(string)file_get_contents($root.'/src/correspondence_files.php');
foreach([
    "is_uploaded_file((string)(\$upload['tmp_name']??''))",
    'correspondence_scan_attachment($path)',
    'WHERE id=? AND scope_key=?',
    'correspondence_attachment_template_use',
] as $fragment)if(!str_contains($files,$fragment))throw new RuntimeException('Attachment template security contract missing: '.$fragment);
$migration=(string)file_get_contents($root.'/database/migrations/055_correspondence_attachment_templates.sql');
if(!str_contains($migration,'scope_key')||!str_contains($migration,'sha256')||!str_contains($migration,'file_data'))throw new RuntimeException('Attachment template migration is incomplete.');

$sms=(string)file_get_contents($root.'/src/sms_center_page.php');
$historyGuard=strpos($sms,"if(\$tab==='history'){");$campaignQuery=strpos($sms,"\$campaigns=query('SELECT id,title");
if($historyGuard===false||$campaignQuery===false||$historyGuard>$campaignQuery)throw new RuntimeException('SMS history must be rendered and queried only on its own tab.');

$import=(string)file_get_contents($root.'/src/registry_import_page.php');
$render=strpos($import,'function render_registry_import(): void');
$hub=strpos($import,'registry_import_upload_hub();',$render===false?0:$render);
$latest=strpos($import,'sy-import-latest',$render===false?0:$render);
if($render===false||$hub===false||$latest===false||$hub>$latest||!str_contains($import,'if($mapping||$p||$result)registry_import_stepper'))throw new RuntimeException('Excel import hub should lead the idle page and the stepper should appear only during an active operation.');

echo "Office automation, SMS and Excel reference-layout contracts passed.\n";

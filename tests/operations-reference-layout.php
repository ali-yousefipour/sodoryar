<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$page=(string)file_get_contents($root.'/src/correspondence_page.php');
$page=str_replace(["\r\n","\r"],"\n",$page);
$primaryStart=strpos($page,"\$navGroups=[\n        ['label'=>'کارتابل','links'=>[\n            'inbox'=>['کارتابل'");
$dispatchStart=strpos($page,"\$navGroups[1]['links']['new']");
$historyStart=strpos($page,"\$navGroups[2]['links']['login_history']");
$archiveStart=strpos($page,"['label'=>'','links'=>[\n            'search'=>['جستجو'");
$extraStart=strpos($page,"['label'=>'سایر پوشه‌ها','links'=>");
if($primaryStart===false||$dispatchStart===false||$historyStart===false||$archiveStart===false||$extraStart===false||$archiveStart>$historyStart||$historyStart>$extraStart)throw new RuntimeException('Navito menu groups are missing or out of order.');
$assertOrdered=static function(string $source,array $items,string $group):void{$cursor=0;foreach($items as $item){$position=strpos($source,$item,$cursor);if($position===false)throw new RuntimeException('Navito item missing or out of order in '.$group.': '.$item);$cursor=$position+strlen($item);}};
$assertOrdered(substr($page,$primaryStart,$dispatchStart-$primaryStart),["'inbox'=>['کارتابل'","'actions'=>['در دست اقدام'","'followup'=>['پیگیری'"],'the inbox group');
$assertOrdered(substr($page,$dispatchStart,$historyStart-$dispatchStart),["\$navGroups[1]['links']['new']=['ایجاد نامه'","\$navGroups[1]['links']['new_message']=['ارسال پیغام'","'drafts'=>['پیش نویس'","'sent'=>['نامه های ارسالی'"],'the create and sent group');
$assertOrdered(substr($page,$archiveStart,$extraStart-$archiveStart),["'search'=>['جستجو'","'archive'=>['بایگانی'","'trash'=>['نامه های حذف شده'","'attachment_templates'=>['الگوهای پیوست'","\$navGroups[2]['links']['login_history']"],'the archive and history group');
if(!str_contains($page,"foreach(\$navGroups as \$group){\$label=(string)(\$group['label']??'')"))throw new RuntimeException('Reference menu group labels are not rendered.');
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

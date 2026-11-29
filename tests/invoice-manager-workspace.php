<?php
declare(strict_types=1);
$management=(string)file_get_contents(__DIR__.'/../src/invoice_management.php');
$index=(string)file_get_contents(__DIR__.'/../public/index.php');
$css=(string)file_get_contents(__DIR__.'/../public/assets/invoice-manager-workspace.css');
$js=(string)file_get_contents(__DIR__.'/../public/assets/invoice-manager-workspace.js');
if(!str_contains($management,'data-manager-workspace')
   ||!str_contains($management,'data-manager-tab')
   ||!str_contains($management,'data-manager-panel="documents"')
   ||!str_contains($management,'data-manager-panel="cash"')
   ||!str_contains($management,'data-manager-panel="trend"')
   ||!str_contains($management,'manager-advanced-filters')
   ||!str_contains($management,'manager-legacy-audit')
   ||!str_contains($management, "if ($f['method']==='cash') $source.=' AND ('.$cashCount.')>0'")
   ||!str_contains($management, 'CASE WHEN COALESCE(pay.payment_count,0)=0')
   ||!str_contains($management,'manager-filter-primary')
   ||!str_contains($index,'recent_method')
   ||!str_contains($index,'invoice-recent-filters')
   ||!str_contains($index,'recent_page')) {
    throw new RuntimeException('The invoice manager must use clear compact tabs with old cash sales visibility.');
}
if(!str_contains($css,'@media(max-width:620px)')
   ||!str_contains($css,'.manager-tab-panel[hidden]')
   ||!str_contains($css,'position:sticky')
   ||!str_contains($js,"event.preventDefault()")
   ||!str_contains($js,'panel.hidden=panel.dataset.managerPanel!==key')
   ||!str_contains($index,'assets/invoice-manager-workspace.css')
   ||!str_contains($index,'assets/invoice-manager-workspace.js')) {
    throw new RuntimeException('Invoice manager responsive styles or tab functionality is not wired.');
}
echo "Professional invoice management tabs, legacy cash access and responsive layout contracts passed.\n";

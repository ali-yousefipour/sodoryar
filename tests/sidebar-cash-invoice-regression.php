<?php
declare(strict_types=1);
$index=(string)file_get_contents(__DIR__.'/../public/index.php');
$manager=(string)file_get_contents(__DIR__.'/../src/invoice_management.php');
$reporting=(string)file_get_contents(__DIR__.'/../src/reporting.php');
$script=(string)file_get_contents(__DIR__.'/../public/assets/app.js');
$css=(string)file_get_contents(__DIR__.'/../public/assets/workspace-refresh.css');
$sprite=(string)file_get_contents(__DIR__.'/../public/assets/sidebar-icons.svg');
$recent=strstr($index,'function render_invoices(');
$management=strstr($manager,'function invoice_management_data(');
if($recent===false || $management===false
    || !str_contains($recent,'LEFT JOIN customers c ON c.id=i.customer_id AND c.company_id=i.company_id')
    || !str_contains($recent,"invoice_listing_branch_sql(\$tenant,'i.branch_id')")
    || !str_contains($management,'LEFT JOIN customers c ON c.id=i.customer_id AND c.company_id=i.company_id')
    || !str_contains($management,"invoice_listing_branch_sql(\$tenant,'i.branch_id')")
    || !str_contains($management,"COALESCE(pay.payment_count,0)=0 AND i.payment_type='cash'")
    || !str_contains($reporting,"\$column.' IS NULL AND '.\$alias.'.user_id=")) {
    throw new RuntimeException('Cash and legacy invoices may disappear from recent or management lists.');
}
if(!str_contains($index,'sidebar-icon-sprite')
    || !str_contains($index,"readfile(__DIR__ . '/assets/sidebar-icons.svg')")
    || !str_contains($index,'aria-expanded="false"')
    || str_contains($index,'assets/sidebar-icons.svg#')
    || !str_contains($script,"sodoryar-nav-accordion-v4")
    || !str_contains($script,"groupState.forEach((_,key)=>groupState.set(key,expand&&key===group))")
    || !str_contains($script,"sodoryar-sidebar-width-v2")
    || !str_contains($script,"cachedSidebarCollapsed()!==null")
    || !str_contains($script,"button.classList.toggle('has-active-page'")
    || !str_contains((string)file_get_contents(__DIR__.'/../public/assets/design-system-audit.css'),'.nav-group-toggle.has-active-page')
    || !str_contains($index,'data-sidebar-owner=')
    || !str_contains($css,'#siteSidebar .sidebar-icon-sprite')) {
    throw new RuntimeException('Sidebar disclosure and local icon contracts are incomplete.');
}
preg_match_all('/\$navItems\[\]=\[[^;]+/',$index,$items);
preg_match_all('/<symbol id="([^"]+)"/',$sprite,$symbols);
$ids=array_flip($symbols[1]);
foreach($items[0] as $item){
    if(preg_match("/\['[^']+','[^']+','([^']+)'/",$item,$match) && !isset($ids[$match[1]]))
        throw new RuntimeException('Sidebar icon missing: '.$match[1]);
}
echo "Cash invoice and collapsed sidebar icon contracts passed.\n";

<?php
declare(strict_types=1);

$index=file_get_contents(__DIR__.'/../public/index.php');
if(!is_string($index))throw new RuntimeException('Could not read the driver registry route.');
$start=strpos($index,"if (\$page==='driver_lookup') {");
$end=strpos($index,"\ntry {",$start===false?0:$start);
if($start===false||$end===false)throw new RuntimeException('Driver registry route was not found.');
$route=substr($index,$start,$end-$start);
if(!str_contains($route,'require_login()')||!str_contains($route,'tenant_id()'))
    throw new RuntimeException('Driver registry must remain restricted to authenticated tenant users.');
if(str_contains($route,"can('customers.view')")||str_contains($route,"can('invoices.create')"))
    throw new RuntimeException('Driver registry lookup must not require customer/invoice permissions.');
if(!str_contains($route,'FROM global_drivers WHERE national_code LIKE ?')||
   !str_contains($route,'FROM global_drivers WHERE national_code=?'))
    throw new RuntimeException('Prefix and exact lookup must use the shared global driver registry.');
if(!str_contains($route,'verify_csrf()')||!str_contains($route,"\$_SERVER['REQUEST_METHOD']!=='POST'"))
    throw new RuntimeException('Driver registry lookup must remain POST-only and CSRF-protected.');
echo "Shared driver registry is available to every authenticated company user and branch.\n";

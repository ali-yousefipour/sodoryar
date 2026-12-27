<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
$required=['invoices.print','invoices.void','invoices.payment_edit','bills.soft_delete','bills.restore','bills.permanent_delete','roles.manage'];
foreach($required as $permission) {
    if(!array_key_exists($permission,permission_catalog())) throw new RuntimeException('Missing permission '.$permission);
}
$index=(string)file_get_contents(__DIR__.'/../public/index.php');
$modules=(string)file_get_contents(__DIR__.'/../src/modules.php');
if(!str_contains($index,"require_permission('invoices.print')")) throw new RuntimeException('Print permission guard missing');
if(!str_contains($index,"require_permission('invoices.void')")) throw new RuntimeException('Void permission guard missing');
if(!str_contains($index,"require_permission('invoices.payment_edit')")) throw new RuntimeException('Payment edit permission guard missing');
if(!str_contains($modules,"WHERE id=? AND company_id=? FOR UPDATE")) throw new RuntimeException('Tenant-scoped bill lock missing');
$auth=(string)file_get_contents(__DIR__.'/../src/auth.php');
$billStart=strpos($modules,"if (\$page === 'bills' && in_array(\$action, ['trash','restore','permanent_delete']");
$billEnd=strpos($modules,"    if (\$page ===", $billStart+10);
$bill=substr($modules,$billStart,$billEnd-$billStart);
$proofPos=strpos($bill,"'bill-permanent-delete'");
$txPos=strpos($bill,'db()->beginTransaction()');
$lockPos=strpos($bill,'auth_assert_fresh_actor($proof)');
if($proofPos===false || $txPos===false || $lockPos===false || !str_contains($bill,'auth_reauthenticate(') || !($proofPos<$txPos && $txPos<$lockPos)
    || !str_contains($auth,'auth_rate_require($operation')
    || !str_contains($auth,'auth_password_verify($password,(string)$row')
    || !str_contains($auth,'SELECT auth_version,is_active FROM users WHERE id=? FOR UPDATE'))
    throw new RuntimeException('Bill deletion must verify current password, reserve an atomic limit, and recheck version under lock.');
if(!str_contains($index,"invoice_create_nonce")) throw new RuntimeException('Invoice idempotency token missing');
echo "Tenant security static-contract checks passed\n";


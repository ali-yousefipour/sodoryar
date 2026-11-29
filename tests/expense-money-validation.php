<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/localization.php';
require dirname(__DIR__).'/src/invoice_payments.php';
require dirname(__DIR__).'/src/expenses.php';

[$items,$total]=expense_items_normalize([
    ['title'=>'چای','quantity'=>'۲','unit'=>'بسته','price'=>'۲۵۰٬۰۰۰'],
    ['title'=>'قند','quantity'=>'٣','unit'=>'بسته','price'=>'۱۰۰٬۰۰۰'],
]);
if($total!==800000||$items[0][5]!==500000||$items[1][5]!==300000)throw new RuntimeException('Expense integer calculation failed');
foreach([
    [],
    [['title'=>'invalid','quantity'=>'0','price'=>'1']],
    [['title'=>'invalid','quantity'=>'1','price'=>'0']],
    [['title'=>'invalid','quantity'=>'1000001','price'=>'1']],
    [['title'=>'invalid','quantity'=>'2','price'=>(string)PHP_INT_MAX]],
    [['title'=>'invalid','quantity'=>'1','price'=>(string)PHP_INT_MAX],['title'=>'overflow','quantity'=>'1','price'=>'1']],
    [['title'=>'invalid','quantity'=>'1e6','price'=>'1']],
    [['title'=>'invalid','quantity'=>'1','price'=>'1,00']],
    [['title'=>'','quantity'=>'1','price'=>'1']],
    ['invalid'],
] as $invalid){
    $rejected=false;try{expense_items_normalize($invalid);}catch(RuntimeException $ex){$rejected=true;}
    if(!$rejected)throw new RuntimeException('Invalid expense item or overflow accepted');
}
foreach(['expenses.view','expenses.create','expenses.export'] as $permission)
    if(!operator_permission_assignable($permission))throw new RuntimeException('Expense permission cannot be delegated independently');
// The expense return/void paths must fail closed on DECIMAL values that do not
// fit PHP integers. Truncating (int) SUM(amount) can silently approve a refund.
if(invoice_checked_total((string)PHP_INT_MAX)!==PHP_INT_MAX)
    throw new RuntimeException('Maximum exact expense balance was rejected.');
$overflow=(string)PHP_INT_MAX.'0';
$rejected=false;
try{invoice_checked_total($overflow);}catch(RuntimeException $ex){$rejected=true;}
if(!$rejected)throw new RuntimeException('Oversized DECIMAL expense balance silently converted.');
$rejected=false;
try{invoice_checked_sum(PHP_INT_MAX,1);}catch(RuntimeException $ex){$rejected=true;}
if(!$rejected)throw new RuntimeException('Accumulated expense returns silently overflowed.');
$returnSource=(string)file_get_contents(dirname(__DIR__).'/src/expense_returns.php');
$voidSource=(string)file_get_contents(dirname(__DIR__).'/src/expense_settlement.php');
$expenseSource=(string)file_get_contents(dirname(__DIR__).'/src/expenses.php');
if(!str_contains($returnSource,'$returned=invoice_checked_total(query(')
    ||!str_contains($returnSource,'$returned=invoice_checked_sum($returned,invoice_checked_total(')
    ||!str_contains($voidSource,'$settled=invoice_checked_total(query(')
    ||!str_contains($voidSource,'invoice_checked_total($old[\'amount\'])!==$amount')
    ||!str_contains($voidSource,'$paid=invoice_checked_total(query(')
    ||!str_contains($voidSource,'$refunded=expense_returns_ready()?invoice_checked_total(query(')
    ||!str_contains($expenseSource, "if(invoice_checked_total(\$p['amount'])>cashbox_expected_cash("))
    throw new RuntimeException('Expense refund/void money precision guards were removed.');
echo "PASS: expense exact Persian/Arabic amounts, invalid inputs, overflow and independent grants\n";

<?php
declare(strict_types=1);
/** Offline regression of direct invoice-total editing with no database access. */
function invoice_payment_amount(mixed $value): int {
    $digits=str_replace([',','٬','،'],'',strtr((string)$value,[
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9'
    ]));
    if(!preg_match('/^[0-9]+$/D',$digits)||(int)$digits<=0)throw new RuntimeException('Invalid amount');
    return (int)$digits;
}
require dirname(__DIR__).'/src/invoice_revisions.php';
function ensure(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
$items=[
    ['service_id'=>11,'service_title'=>'خدمت ثبت‌شده','price'=>60000],
    ['service_id'=>null,'service_title'=>'قلم موردی','price'=>40000]
];
[$changed,$total]=invoice_revision_reconcile_total($items,100000,'۱۵۰٬۰۰۰',false);
ensure($total===150000 && $changed[0]['price']===60000 && $changed[1]['price']===90000,'Total adjustment must preserve the first item.');
ensure($items[1]['price']===40000,'Original snapshot must not be mutated.');
[$same,$total]=invoice_revision_reconcile_total($items,100000,'100000',false);
ensure($same===$items && $total===100000,'Unchanged amount must preserve items.');
[$down,$total]=invoice_revision_reconcile_total($items,100000,'80000',false);
ensure($total===80000 && $down[1]['price']===20000,'Total reduction must reconcile to final item.');
try {
    invoice_revision_reconcile_total($items,100000,'50000',false);
    throw new RuntimeException('Reduction below other item totals must fail.');
} catch(RuntimeException $ex) {
    ensure(str_contains($ex->getMessage(),'سایر اقلام'),'Invalid reduction should be rejected.');
}
$services=[['service_id'=>11,'service_title'=>'خدمت ثبت‌شده','price'=>100000]];
try {
    invoice_revision_reconcile_total($services,100000,'120000',false);
    throw new RuntimeException('Tariff exception requires approval.');
} catch(RuntimeException $ex) {
    ensure(str_contains($ex->getMessage(),'استثنای تعرفه'),'Missing tariff approval must be rejected.');
}
[$changed,$total]=invoice_revision_reconcile_total($services,100000,'120000',true);
ensure($total===120000 && $changed[0]['price']===120000,'Approved exception must update item total.');
echo "Invoice total correction contract tests passed.\n";

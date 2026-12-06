<?php
declare(strict_types=1);
/** Standalone contract for unified invoice revision of original receipt metadata. */
$oldRows=[['id'=>71,'payment_method'=>'pos','amount'=>500,'terminal_id'=>4,'tracking_number'=>'OLD-10','reference_number'=>'R1','paid_at'=>'2026-12-01 10:00:00']];
$updates=[];$corrections=0;
function get_invoice_payment_rows(int $tenant,int $invoiceId): array {
    global $oldRows;return $oldRows;
}
function invoice_payment_amount(mixed $value): int {
    $digits=str_replace([',','٬','،'],'',strtr((string)$value,[
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9'
    ]));
    if(!preg_match('/^[0-9]+$/D',$digits)||(int)$digits<1)throw new RuntimeException('Invalid payment amount');
    return (int)$digits;
}
function invoice_checked_total(mixed $value): int {return (int)$value;}
function invoice_checked_sum(int $a,int $b): int {return $a+$b;}
function ascii_digits(string $value): string {return $value;}
function invoice_payment_rows(array $rows,int $total): array {
    foreach($rows as $row){
        if(invoice_payment_amount($row['amount'])!==$total)throw new RuntimeException('Payment total changed');
    }
    return $rows;
}
function correct_invoice_payment_rows(int $tenant,int $invoiceId,array $old,array $replacement,string $reason): array {
    global $oldRows,$corrections;
    $corrections++;
    if((int)$old[0]['amount']!==invoice_payment_amount($replacement[0]['amount']))throw new RuntimeException('Original payment modified');
    $oldRows[0]['tracking_number']=$replacement[0]['tracking'];
    return [['before'=>$old[0],'after'=>$oldRows[0]]];
}
function query(string $sql,array $args=[]): object {
    global $updates;$updates[]=[$sql,$args];
    return new class {};
}
require dirname(__DIR__).'/src/invoice_revisions.php';
function ensure(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
$same=[['id'=>71,'method'=>'pos','amount'=>'۵۰۰','terminal'=>'4','tracking'=>'OLD-10','reference'=>'R1']];
ensure(invoice_revision_correct_receipts(3,10,$same,'Documented correction')===[],'Unchanged receipt cannot be rewritten');
ensure($corrections===0,'No-op receipt revision mutated original collection');
$changed=$same;$changed[0]['tracking']='NEW-11';
$history=invoice_revision_correct_receipts(3,10,$changed,'Documented correction');
ensure($corrections===1 && count($history)===1,'Changed tracking must be corrected once');
ensure(str_contains($updates[0][0],'UPDATE invoices SET payment_type'),'Invoice summary must reflect corrected receipts');
$invalid=$same;$invalid[0]['id']=72;
try {
    invoice_revision_correct_receipts(3,10,$invalid,'Documented correction');
    throw new RuntimeException('Tampered payment identity was accepted');
} catch(RuntimeException $ex) {
    ensure(str_contains($ex->getMessage(),'شناسه'),'Incorrect identity validation');
}
echo "Unified invoice receipt revision contracts passed.\n";

<?php
declare(strict_types=1);

/**
 * Voided invoice receipts and their matching refunds are audit-only.
 * Operational cashbox totals must ignore both sides of the voided invoice.
 */
$GLOBALS['cashbox_test_queries']=[];
final class CashboxTestResult {
    public function __construct(private mixed $row) {}
    public function fetch(): mixed {return $this->row;}
    public function fetchColumn(): mixed {return $this->row;}
}
function database_table_exists(string $table): bool {
    return $table==='invoice_voids';
}
function invoice_void_refunds_ready(): bool {return true;}
function query(string $sql,array $params=[]): CashboxTestResult {
    $GLOBALS['cashbox_test_queries'][]=[$sql,$params];
    if(str_contains($sql,'COUNT(p.id) receipts')){
        return new CashboxTestResult(['receipts'=>0,'cash'=>'0','pos'=>'0']);
    }
    if(str_contains($sql,'FROM cash_shift_adjustments a WHERE')){
        return new CashboxTestResult(['incoming'=>'0','outgoing'=>'0']);
    }
    if(str_contains($sql,'SELECT s.opening_cash')){
        return new CashboxTestResult('100');
    }
    throw new RuntimeException('Unexpected SQL in cashbox regression: '.$sql);
}
require dirname(__DIR__).'/src/cashbox.php';
$totals=cashbox_shift_totals(7,19);
if($totals!==['receipts'=>0,'cash'=>0,'pos'=>0,'incoming'=>0,'outgoing'=>0])
    throw new RuntimeException('Voided invoice still counted in operational cashbox totals.');
$expected=cashbox_expected_cash(7,19);
if($expected!==100)throw new RuntimeException('Voided invoice or refund affected operational cashbox expected cash.');
foreach($GLOBALS['cashbox_test_queries'] as [$sql,$params]){
    if(str_contains($sql,'invoice_payments') &&
        (!str_contains($sql,'p.voided_at IS NULL')||!str_contains($sql,'invoice_voids')))
        throw new RuntimeException('Voided receipts must be excluded from cashbox queries.');
    if(str_contains($sql,'cash_shift_adjustments') && !str_contains($sql,'invoice_void_refunds'))
        throw new RuntimeException('Matching void refund adjustments must be excluded from cashbox totals.');
}
if(count($GLOBALS['cashbox_test_queries'])!==3)throw new RuntimeException('Unexpected number of cashbox queries.');
echo "Voided invoice cashbox exclusion regression passed\n";

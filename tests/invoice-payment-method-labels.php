<?php
declare(strict_types=1);

// Regression coverage for the distinction between original invoice method
// and effective, non-voided receipt allocation. No database is required.
require dirname(__DIR__).'/src/invoice_management.php';

$cases = [
    [['payment_type'=>'cash','cash_count'=>1,'pos_count'=>0], 'نقدی'],
    [['payment_type'=>'pos','cash_count'=>0,'pos_count'=>1], 'کارتخوان'],
    [['payment_type'=>'cash','cash_count'=>1,'pos_count'=>1], 'ترکیبی'],
    [['payment_type'=>'cash','cash_count'=>0,'pos_count'=>1], 'کارتخوان (ثبت اولیه نقدی)'],
    [['payment_type'=>'pos','cash_count'=>1,'pos_count'=>0], 'نقدی (ثبت اولیه کارتخوان)'],
    [['payment_type'=>'cash','cash_count'=>0,'pos_count'=>0], 'نقدی (بدون دریافت ثبت‌شده)'],
    [['payment_type'=>'pos','cash_count'=>0,'pos_count'=>0], 'کارتخوان (بدون دریافت ثبت‌شده)'],
];
foreach ($cases as $index => [$invoice, $expected]) {
    $actual = invoice_management_method_label($invoice);
    if ($actual !== $expected) {
        throw new RuntimeException("Invoice method label regression at fixture {$index}");
    }
}
echo "Invoice payment method label tests passed\n";

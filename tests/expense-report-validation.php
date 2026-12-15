<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/localization.php';
require dirname(__DIR__).'/src/invoice_payments.php';
require dirname(__DIR__).'/src/cashbox.php';
require dirname(__DIR__).'/src/expenses_page.php';
require dirname(__DIR__).'/src/expense_report_center.php';

if(count(expense_report_catalog())!==19)throw new RuntimeException('Missing required expense report');
$filter=expense_center_filters(['report'=>'monthly','from'=>'۱۴۰۵/۰۹/۰۱','to'=>'۱۴۰۵/۰۹/۳۰','minimum'=>'۱٬۰۰۰','maximum'=>'۵٬۰۰۰','columns'=>['date','amount']]);
if($filter['from_iso']!=='2026-11-22'||$filter['minimum']!=='1000'||count(expense_center_selected_columns($filter))!==2)throw new RuntimeException('Expense report filter normalization failed');
foreach([['report'=>'unknown'],['from'=>'۱۴۰۵/۱۳/۰۱'],['minimum'=>'100','maximum'=>'99'],['columns'=>['amount; DROP TABLE expenses']],['q'=>['bad']]] as $invalid){
    $blocked=false;try{$f=expense_center_filters($invalid);expense_center_selected_columns($f);}catch(RuntimeException $ex){$blocked=true;}
    if(!$blocked)throw new RuntimeException('Invalid expense report filter accepted');
}
if(expense_report_add(200000,'-50000')!==150000||expense_report_add(0,'60784000')!==60784000)throw new RuntimeException('Exact report arithmetic failed');
$blocked=false;try{expense_report_add(PHP_INT_MAX,'1');}catch(RuntimeException $ex){$blocked=true;}
if(!$blocked)throw new RuntimeException('Report sum overflow accepted');
$markup=(string)file_get_contents(dirname(__DIR__).'/src/expense_report_center.php');
$expensePage=(string)file_get_contents(dirname(__DIR__).'/src/expenses_page.php');
$style=(string)file_get_contents(dirname(__DIR__).'/public/assets/expenses.css');
foreach([
    'class="card expense-report-workspace"',
    'class="expense-report-actions"',
    'class="table-wrap expense-report-results" role="region" tabindex="0"',
    'name="export" value="xlsx"',
    'name="export" value="pdf"',
] as $fragment){
    if(!str_contains($markup,$fragment))throw new RuntimeException('Specialized report UI missing: '.$fragment);
}
foreach([
    '<h1>هزینه‌ها</h1>',
    'class="expense-list-actions" role="group" aria-label="عملیات فهرست هزینه‌ها"',
] as $fragment){
    if(!str_contains($expensePage,$fragment))throw new RuntimeException('Expense list accessibility missing: '.$fragment);
}
foreach([
    '.expense-report-actions{grid-column:1/-1',
    '.expense-report-results:focus-visible',
    '@media(max-width:620px)',
    '.expense-report-workspace [data-expense-report-form]',
    '.content>.expense-report-print{display:block!important;page:expenseReportPage',
    '@page expenseReportPage{size:A4 landscape',
    '.expense-report-results thead{display:table-header-group}',
    '.expense-report-results tfoot{display:table-row-group}',
    '@media print'
] as $fragment){
    if(!str_contains($style,$fragment))throw new RuntimeException('Specialized report responsive CSS missing: '.$fragment);
}
echo "PASS: 19 expense reports, Jalali filters, column selection, signed exact totals and invalid/overflow rejection\n";

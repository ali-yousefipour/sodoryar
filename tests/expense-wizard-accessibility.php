<?php
declare(strict_types=1);
/**
 * Expense wizard UX contracts: keyboard navigation, responsive layout, and
 * meaningful inline errors. No production DB or browser writes.
 */
$markup=(string)file_get_contents(dirname(__DIR__).'/src/expenses_page.php');
$css=(string)file_get_contents(dirname(__DIR__).'/public/assets/expenses.css');
$js=(string)file_get_contents(dirname(__DIR__).'/public/assets/expenses.js');

foreach([
    'aria-labelledby="expenseDialogTitle"',
    'id="expenseStep" role="status" aria-live="polite" tabindex="-1"',
    'id="expenseWizardError" class="expense-wizard-error" role="alert" tabindex="-1" hidden',
    'data-expense-close aria-label="بستن پنجره ثبت هزینه"',
] as $fragment) {
    if(!str_contains($markup,$fragment))throw new RuntimeException('Expense wizard accessible markup missing: '.$fragment);
}
foreach([
    '.expense-dialog > form',
    'display: flex',
    'flex-direction: column',
    '.expense-dialog [data-exp-step]',
    'overflow-y: auto',
    'overscroll-behavior: contain',
    '.expense-wizard-actions',
    'env(safe-area-inset-bottom)',
    '@media(max-width:700px)',
    'grid-template-columns: minmax(0, 1fr)',
    ':focus-visible',
    '@media(prefers-reduced-motion:reduce)',
    '@media print',
] as $fragment) {
    if(!str_contains($css,$fragment))throw new RuntimeException('Expense wizard responsive CSS missing: '.$fragment);
}
foreach([
    'showError(',
    "error.textContent = message",
    "error.hidden = !message",
    "stepStatus.focus({preventScroll:true})",
    "section.setAttribute('aria-hidden'",
    "dialog.querySelector('[data-expense-close]')",
    "dialog.addEventListener('close'",
    "expenseAddItem",
    "expenseAddPayment",
] as $fragment) {
    if(!str_contains($js,$fragment))throw new RuntimeException('Expense wizard keyboard/validation behavior missing: '.$fragment);
}
if(str_contains($js,"alert('جمع نهایی")||str_contains($js,"alert('جمع پرداخت‌ها"))
    throw new RuntimeException('Expense wizard must render inline validation errors instead of blocking alerts.');
echo "PASS: accessible expense wizard, narrow layout, visible errors, focus recovery and print isolation\n";

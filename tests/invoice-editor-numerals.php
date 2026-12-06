<?php
declare(strict_types=1);
/** Structural protection for the single compact invoice editor and numeral policy. */
$index=file_get_contents(__DIR__.'/../public/index.php');
$css=file_get_contents(__DIR__.'/../public/assets/invoice-redesign.css');
$tabScript=file_get_contents(__DIR__.'/../public/assets/invoice-editor-compact.js');
$digits=file_get_contents(__DIR__.'/../public/assets/persian-numerals.js');
$start=strpos($index,'function render_invoice_edit_dialog(');
$end=strpos($index,'function render_invoices(',$start===false?0:$start);
if($start===false||$end===false||$end<=$start)throw new RuntimeException('Invoice editor renderer missing.');
$renderer=substr($index,$start,$end-$start);
$revision=(string)file_get_contents(__DIR__.'/../src/invoice_revisions.php');
$responsive=(string)file_get_contents(__DIR__.'/../public/assets/design-system-audit.css');
if(substr_count($renderer,'<dialog class=')!==1
   ||!str_contains($renderer,'invoice-editor-unified')
   ||str_contains($renderer,'data-invoice-tab=')
   ||!str_contains($renderer,'data-invoice-unified-load')
   ||!str_contains($renderer,'data-unified-invoice-date')
   ||!str_contains($renderer,'render_invoice_payment_replace_dialog')
   ||!str_contains($revision,'data-invoice-revision-form')
   ||!str_contains($revision,'data-revision-items')
   ||!str_contains($revision,'evidence_reference')
   ||!str_contains($revision,'revision_evidence')
   ||!str_contains($responsive,'invoice-editor-unified .invoice-edit-item')
   ||!str_contains($responsive,'invoice-edit-actions')
   ||!str_contains($tabScript,'data-invoice-unified-load')
   ||!str_contains($tabScript,'form.reportValidity()')) {
    throw new RuntimeException('Unified invoice editor contract failed.');
}
if(!str_contains($digits,'MutationObserver')
   ||!str_contains($digits,"NodeFilter.SHOW_TEXT")
   ||!str_contains($digits,"element.hasAttribute('pattern')")
   ||!str_contains($digits,"element.dataset.moneyInput!==undefined")
   ||!str_contains($digits,"document.addEventListener('formdata'")
   ||!str_contains($digits,"input.lang='fa-IR'")) {
    throw new RuntimeException('Numeral localization missed dynamic text or safe input boundaries.');
}
if(!str_contains($index,'assets/invoice-editor-compact.js')
   ||!str_contains($index,'assets/persian-numerals.js')) {
    throw new RuntimeException('Global numeral and editor assets not loaded.');
}
echo "Unified invoice editor and Persian numeral safety contracts passed.\n";

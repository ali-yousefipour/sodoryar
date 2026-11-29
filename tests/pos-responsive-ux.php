<?php
declare(strict_types=1);
/** POS UI contracts: responsive, keyboard accessible and conditional custom brand. */
$markup=(string)file_get_contents(dirname(__DIR__).'/src/modules.php');
$css=(string)file_get_contents(dirname(__DIR__).'/public/assets/iam-ux.css');
$js=(string)file_get_contents(dirname(__DIR__).'/public/assets/pos-provider.js');
foreach([
    'class="pos-provider-control"',
    'data-pos-provider-status role="status" aria-live="polite"',
    "hash_file('sha256',is_file(__DIR__.'/../public/assets/pos-provider.js')",
    'class="table-wrap pos-devices-table" role="region" tabindex="0"',
    'class="app-dialog pos-edit-dialog"',
    'data-pos-edit-other',
    "dirname(__DIR__,2).'/assets/pos-provider.js'",
] as $fragment) {
    if(!str_contains($markup,$fragment))throw new RuntimeException('Missing POS UI markup: '.$fragment);
}
foreach([
    '.pos-edit-dialog',
    '.pos-devices-table:focus-visible',
    '.pos-edit-dialog .dialog-actions',
    'env(safe-area-inset-bottom)',
    '@media(max-width:600px)',
    'min-height:44px',
] as $fragment) {
    if(!str_contains($css,$fragment))throw new RuntimeException('Missing POS responsive style: '.$fragment);
}
foreach([
    "document.querySelectorAll('.pos-edit-dialog')",
    "select.value==='other'",
    'other.hidden=!custom',
    'input.disabled=!custom',
    'input.required=custom',
    "select.addEventListener('change',syncEdit)",
] as $fragment) {
    if(!str_contains($js,$fragment))throw new RuntimeException('Missing POS provider edit behavior: '.$fragment);
}
if(str_contains($markup,'assets/pos-provider.js?v=1'))
    throw new RuntimeException('POS provider script must be content-versioned for cache coherence.');
echo "PASS: responsive POS table, conditional edit custom provider, focus and script versioning\n";

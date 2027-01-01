<?php
declare(strict_types=1);
$bootstrap=file_get_contents(__DIR__.'/../src/bootstrap.php');
foreach(['ascii_digits','fa_digits'] as $helper){
    if(!preg_match('/function '.preg_quote($helper,'/').'\([^}]+\n}/u',$bootstrap,$match))throw new RuntimeException('Missing canonical digit helper');
    eval($match[0]);
}
require __DIR__.'/../src/appointments_intake.php';
foreach(['TAMDID-002'=>'۲','A-۰۰۱'=>'۱','QAE-100'=>'۱۰۰','000'=>'۰','R-0101'=>'۱۰۱'] as $input=>$expected){
    if(appointment_number_label($input)!==$expected)throw new RuntimeException('Display number mismatch');
}
echo "PASS: numeric Persian presentation preserves internal service-prefixed identifiers.\n";

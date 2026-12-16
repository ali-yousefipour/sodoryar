<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/sms_settings.php';
function sms_assert(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
function sms_must_fail(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new LogicException('Expected rejection');}
$key=str_repeat('K',32);
$a=sms_credentials_encrypt(1,'mock-user','mock-password',$key);
$b=sms_credentials_encrypt(1,'mock-user','mock-password',$key);
sms_assert($a!==$b,'Credential envelopes need fresh random nonces');
sms_assert(!str_contains($a,'mock-password'),'Credentials must be encrypted');
sms_assert(sms_credentials_decrypt(1,$a,$key)===['username'=>'mock-user','password'=>'mock-password'],'Encryption round trip');
sms_must_fail(fn()=>sms_credentials_decrypt(2,$a,$key));
sms_must_fail(fn()=>sms_credentials_decrypt(1,$a,str_repeat('J',32)));
sms_must_fail(fn()=>sms_key_decode('bad-key'));
$r=sms_negin_classify_send((object)['SendSmsResult'=>-1,'pMessageIds'=>(object)['long'=>['1234567890123456789']]]);
sms_assert($r['status']==='accepted'&&$r['provider_id']==='1234567890123456789','Preserve exact provider identifier');
sms_assert(sms_negin_classify_send((object)['SendSmsResult'=>18])['status']==='failed','Definite provider rejection');
sms_assert(sms_negin_classify_send((object)['SendSmsResult'=>-1])['status']==='unknown','Ambiguous result must not be retried');
echo "SMS credential encryption, tenant binding and provider response contracts passed.\n";

if(sms_budget_amount('۱٬۲۳۴',1000000)!==1234)throw new RuntimeException('Rial normalization failed');

foreach(['1,5','۱٬۲','1.5',[]] as $invalid){$rejected=false;try{sms_budget_amount($invalid,1000000);}catch(RuntimeException $e){$rejected=true;}if(!$rejected)throw new RuntimeException('Malformed budget accepted');}

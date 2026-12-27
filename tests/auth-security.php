<?php
declare(strict_types=1);
require __DIR__.'/../src/auth.php';
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function rejects(callable $fn): bool {try{$fn();return false;}catch(RuntimeException){return true;}}
check(rejects(fn()=>auth_password_policy(str_repeat('آ',14))),'14 Persian characters rejected');
check(mb_strlen(auth_password_policy(str_repeat('آ',15)),'UTF-8')===15,'15 Persian characters accepted');
check(rejects(fn()=>auth_password_policy(str_repeat('a',129))),'129 ASCII characters rejected');
$long=str_repeat('آ',128);
check(auth_password_verify($long,auth_password_hash($long,$long)),'128 Unicode characters verified');
check(rejects(fn()=>auth_password_hash(str_repeat('a',15),str_repeat('b',15))),'confirmation required to match');
$legacy=password_hash('old-test-password',PASSWORD_BCRYPT,['cost'=>4]);
check(auth_password_verify('old-test-password',$legacy),'legacy bcrypt remains valid');
check(!auth_password_verify('wrong',$legacy),'invalid legacy password rejected');
$hash=auth_password_hash(str_repeat("e\u{0301}",15));
check(auth_password_verify(str_repeat("é",15),$hash),'NFC equivalent passwords match');
check(!auth_version_matches('2',2)&&!auth_version_matches(null,2)&&!auth_version_matches(1,2)&&auth_version_matches(2,2),'version mandatory and exact');
$now=100000;
check(auth_session_expired(['issued_at'=>$now-28800,'last_activity'=>$now-1],$now),'absolute expiry');
check(auth_session_expired(['issued_at'=>$now-2000,'last_activity'=>$now-1800],$now),'idle expiry');
check(!auth_session_expired(['issued_at'=>$now-100,'last_activity'=>$now-1],$now),'fresh session valid');
$wrapped=AUTH_BCRYPT_PREFIX.password_hash(auth_bcrypt_material($long),PASSWORD_BCRYPT,['cost'=>4]);
check(auth_password_verify($long,$wrapped)&&!auth_password_verify(substr($long,0,-2).'ب',$wrapped),'bcrypt fallback does not truncate');
$_SESSION=['user'=>['id'=>1,'company_id'=>2]];
AuthRequestContext::setExtensionActor(['id'=>3,'company_id'=>4,'auth_version'=>5,'role'=>'operator','full_name'=>'Test']);
check($_SESSION['user']['id']===1&&AuthRequestContext::extensionActor()['id']===3,'extension context independent');

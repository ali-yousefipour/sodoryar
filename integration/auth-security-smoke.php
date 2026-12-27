<?php
declare(strict_types=1);
if(getenv('SODORYAR_INTEGRATION')!=='1'||getenv('DB_NAME')!=='sodoryar_integration_test'||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))exit(2);
require __DIR__.'/../src/bootstrap.php';
function ensure(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
if(($argv[1]??'')==='worker'){
    $id=(int)$argv[2];$_SESSION['user']=['id'=>$id,'company_id'=>null,'role'=>'superadmin','full_name'=>'CI'];
    $_SESSION['auth_version']=1;
    try{auth_change_password($id,1,'CI-legacy-password-only','CI-new-password-'.$argv[3],'CI-new-password-'.$argv[3]);exit(0);}
    catch(RuntimeException $e){exit(3);}
}
foreach(['059','060'] as $migration){
    $path=glob(__DIR__.'/../database/migrations/'.$migration.'_*.sql')[0];
    $raw=preg_replace('/^\s*--[^\n]*(?:\n|$)/m','',(string)file_get_contents($path));
    foreach(explode(';',$raw) as $sql){if(trim($sql)!=='')db()->query($sql)->closeCursor();}
}
$legacy=password_hash('CI-legacy-password-only',PASSWORD_BCRYPT,['cost'=>4]);
$name='ci_auth_'.bin2hex(random_bytes(5));
query("INSERT INTO users(company_id,username,password_hash,full_name,role) VALUES(NULL,?,?,'CI Auth','superadmin')",[$name,$legacy]);$id=(int)db()->lastInsertId();
$u=auth_login_user($name,'CI-legacy-password-only');
$now=(string)query('SELECT password_hash FROM users WHERE id=?',[$id])->fetchColumn();
ensure((bool)$u && $now!==$legacy && auth_password_verify('CI-legacy-password-only',$now),'legacy hash upgraded after successful login');
$locks=[];$processes=[];
try{
    // Hold user row so both independent processes arrive before either writes.
    db()->beginTransaction();query('SELECT id FROM users WHERE id=? FOR UPDATE',[$id])->fetch();
    foreach(['alpha','bravo'] as $suffix){
        $proc=proc_open([PHP_BINARY,__FILE__,'worker',(string)$id,$suffix],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($proc))throw new RuntimeException('worker startup failed');
        fclose($pipes[0]);$processes[]=[$proc,$pipes];
    }
    usleep(300000);db()->commit();$codes=[];
    foreach($processes as [$proc,$pipes]){stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$codes[]=proc_close($proc);if($err!=='')throw new RuntimeException('Unexpected authentication worker error');}
    sort($codes);ensure($codes===[0,3],'exactly one concurrent password change succeeds');
    ensure((int)query('SELECT auth_version FROM users WHERE id=?',[$id])->fetchColumn()===2,'password update increments version once');
}finally{if(db()->inTransaction())db()->rollBack();}
$op='ci-rate-'.bin2hex(random_bytes(5));$_SERVER['REMOTE_ADDR']='192.0.2.1';
ensure(auth_rate_reserve($op,'needle',2,5)!==null&&auth_rate_reserve($op,'needle',2,5)!==null&&auth_rate_reserve($op,'needle',2,5)===null,'atomic account rate limit blocks subsequent attempts');
ensure(auth_rate_reserve($op,'other',5,5)!==null,'independent account allowed below IP cap');

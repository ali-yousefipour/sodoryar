<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SODORYAR_INTEGRATION')!=='1'||getenv('DB_NAME')!=='sodoryar_integration_test'||!in_array(getenv('DB_HOST'),['127.0.0.1','localhost'],true))exit(2);
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/localization.php';
require dirname(__DIR__).'/src/modules.php';
require dirname(__DIR__).'/src/branches.php';
require dirname(__DIR__).'/src/appointments.php';
[$script,$mode,$tenant,$branch,$actor,$target]=$argv;
$tenant=(int)$tenant;$branch=(int)$branch;$actor=(int)$actor;$target=(int)$target;
$u=query('SELECT * FROM users WHERE id=? AND company_id=? AND is_active=1',[$actor,$tenant])->fetch();
if(!$u)exit(2);$_SESSION['user']=$u;$_SESSION['auth_version']=(int)$u['auth_version'];
try{
    $result=$mode==='issue'?appointment_issue($tenant,$branch,$actor,$target):appointment_command($tenant,$branch,$actor,['operation'=>'call','appointment_id'=>$target,'booth'=>'1','request_key'=>bin2hex(random_bytes(16))]);
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
}catch(RuntimeException $e){echo json_encode(['ok'=>false,'error_type'=>get_class($e),'error_code'=>$e->getCode(),'driver_code'=>$e instanceof PDOException?($e->errorInfo[1]??null):null],JSON_THROW_ON_ERROR);}

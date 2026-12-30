<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';

$lockName='sodoryar:activity-log-retention';
$locked=(int)query('SELECT GET_LOCK(?,0)',[$lockName])->fetchColumn();
if($locked!==1){fwrite(STDOUT,"Activity log cleanup already running; skipped.\n");exit(0);}
try{
    $deleted=0;$batchSize=1000;
    do{
        $count=query('DELETE FROM activity_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY) ORDER BY created_at,id LIMIT '.(int)$batchSize)->rowCount();
        $deleted+=$count;
    }while($count===$batchSize);
    fwrite(STDOUT,"Activity log cleanup complete; deleted ".$deleted." expired rows.\n");
}catch(Throwable $e){
    fwrite(STDERR,"Activity log cleanup failed safely.\n");exit(1);
}finally{
    query('SELECT RELEASE_LOCK(?)',[$lockName]);
}

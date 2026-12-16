<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/localization.php';
require_once __DIR__.'/registry_import.php';
require_once __DIR__.'/registry_reference.php';
require_once __DIR__.'/registry_mapping.php';
require_once __DIR__.'/registry_queue.php';
if(!registry_queue_ready()||!registry_reference_ready()||!registry_mapping_staging_ready()){fwrite(STDERR,"Required migrations missing.\n");exit(2);}
registry_mapping_cleanup_expired();
if(config('REGISTRY_IMPORT_WORKER_ENABLED','0')!=='1'){echo "Registry import worker disabled.\n";exit(0);}
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
try{registry_queue_process_one();}catch(Throwable $e){fwrite(STDERR,"Registry worker failed safely.\n");exit(1);}

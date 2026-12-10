<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$key=(string)($_GET['key']??'');
if($key===''||!hash_equals((string)$config['purge_key'],$key)){http_response_code(404);exit('Not found');}
try{
    $result=purgeOldData();
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OK';
}catch(Throwable $e){http_response_code(500);header('Content-Type: text/plain; charset=utf-8');echo 'Cleanup failed';}

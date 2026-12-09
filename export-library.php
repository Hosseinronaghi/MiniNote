<?php
require __DIR__.'/app/bootstrap.php';
$user=require_auth();$uid=(int)$user['id'];
if(!module_user_can($db,$uid,'favorites','view')){http_response_code(403);exit;}
try{$data=library_export($db,$uid);header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="mininote-library-'.date('Ymd-His').'.json"');echo json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
catch(Throwable $e){mininote_log_event($config,'error','Library export failed',['detail'=>$e->getMessage()]);http_response_code(500);exit('خروجی ساخته نشد.');}

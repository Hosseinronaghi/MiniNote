<?php
require __DIR__.'/app/bootstrap.php';
$user=require_admin($db);
$name=(string)($_GET['name']??'');$path=professional_backup_path($config,$name);
if(!$path){http_response_code(404);exit('Backup not found');}
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="'.basename($path).'"');
header('Content-Length: '.filesize($path));
header('Cache-Control: private, no-store');
if(strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'))==='HEAD')exit;
readfile($path);

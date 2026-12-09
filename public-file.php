<?php
require __DIR__ . '/app/bootstrap.php';
if(!module_public_enabled($db,'files')){http_response_code(404);exit('فایل پیدا نشد.');}
$name='';$path='';$mime='application/octet-stream';$cachePublic=false;
$manual=trim((string)($_GET['manual']??''));
if($manual!==''){
    $manual=str_replace('\\','/',rawurldecode($manual));$candidate=public_manual_file_path($config,$manual);
    $ext=strtolower((string)pathinfo($manual,PATHINFO_EXTENSION));
    if($candidate===null||in_array($ext,blocked_upload_extensions(),true)){http_response_code(404);exit('فایل پیدا نشد.');}
    $name=basename($manual);$path=$candidate;$mime=(string)(function_exists('mime_content_type')?@mime_content_type($candidate):'application/octet-stream');$cachePublic=true;
}else{
    $token=preg_replace('/[^A-Za-z0-9_-]/','',(string)($_GET['token']??''));
    if($token===''){http_response_code(404);exit('فایل پیدا نشد.');}
    $q=$db->prepare("SELECT uf.*, 'library' source FROM user_files uf JOIN users u ON u.id=uf.user_id AND u.is_active=1 WHERE uf.share_token=? AND uf.visibility IN ('share','public') LIMIT 1");$q->execute([$token]);$f=$q->fetch();
    if(!$f){$q=$db->prepare("SELECT pf.*, 'project' source FROM project_files pf JOIN projects p ON p.id=pf.project_id AND p.is_archived=0 JOIN users u ON u.id=p.user_id AND u.is_active=1 WHERE pf.share_token=? AND pf.visibility IN ('share','public') LIMIT 1");$q->execute([$token]);$f=$q->fetch();}
    if(!$f){http_response_code(404);exit('فایل پیدا نشد.');}
    $name=(string)$f['original_name'];$path=managed_upload_path($config,(string)($f['stored_name']??''))??'';$mime=(string)($f['mime_type']??$mime);$cachePublic=(string)($f['visibility']??'')==='public';
}
if(!is_file($path)){http_response_code(404);exit('فایل روی سرور موجود نیست.');}
require_once __DIR__.'/app/file_response.php';
mininote_send_file($path,$name,$mime,($_GET["inline"]??"")==="1");

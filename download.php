<?php
require __DIR__ . '/app/bootstrap.php';
$user = require_auth();
$uid = (int)$user['id'];
$id = max(0, (int)($_GET['id'] ?? 0));
$source=(string)($_GET['source']??'project');
$resolvedPath='';
if($source==='library'){
    if(!module_user_can($db,$uid,'files','view')){http_response_code(403);exit('دسترسی به فایل‌ها مجاز نیست.');}
    $stmt=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$stmt->execute([$id,$uid]);$file=$stmt->fetch();
}elseif($source==='note-media'){
    if(!module_user_can($db,$uid,'notes','view')){http_response_code(403);exit('دسترسی به رسانه یادداشت مجاز نیست.');}
    $stmt=$db->prepare('SELECT nm.public_filename,nm.user_file_id,n.user_id,uf.original_name,uf.stored_name,uf.mime_type FROM note_media nm JOIN notes n ON n.id=nm.note_id LEFT JOIN user_files uf ON uf.id=nm.user_file_id AND uf.user_id=n.user_id WHERE nm.id=? AND n.user_id=?');$stmt->execute([$id,$uid]);$file=$stmt->fetch();
    if($file&&!empty($file['user_file_id'])&&empty($file['stored_name']))$file=false;
    if($file&&empty($file['user_file_id'])){$match=null;foreach(public_manual_files($config)as$manual)if(hash_equals((string)$manual['relative'],(string)$file['public_filename'])){$match=$manual;break;}if(!$match)$file=false;else{$file['original_name']=$match['name'];$file['mime_type']=function_exists('mime_content_type')?(string)(mime_content_type((string)$match['path'])?:'application/octet-stream'):'application/octet-stream';$resolvedPath=(string)$match['path'];}}
}elseif($source==='inbox'){
    if(!module_user_can($db,$uid,'inbox','view')){http_response_code(403);exit('دسترسی به فایل صندوق ورودی مجاز نیست.');}
    $stmt=$db->prepare('SELECT uf.*,i.user_id inbox_user_id FROM inbox_items i JOIN user_files uf ON uf.id=i.file_id AND uf.user_id=i.user_id WHERE i.id=? AND i.user_id=?');$stmt->execute([$id,$uid]);$file=$stmt->fetch();
}elseif($source==='project'){
    if(!module_user_can($db,$uid,'projects','view')){http_response_code(403);exit('دسترسی به فایل‌های پروژه مجاز نیست.');}
    $stmt=$db->prepare('SELECT pf.*,p.user_id FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.id=?');$stmt->execute([$id]);$file=$stmt->fetch();
    if($file && (int)$file['user_id']!==$uid)$file=false;
}else $file=false;
if (!$file) { http_response_code(404); exit('فایل پیدا نشد.'); }
$path = $resolvedPath!==''?$resolvedPath:managed_upload_path($config,(string)($file['stored_name']??''));
if ($path===null || !is_file($path)) { http_response_code(404); exit('فایل روی سرور موجود نیست.'); }
require_once __DIR__.'/app/file_response.php';
mininote_send_file($path,(string)$file["original_name"],(string)($file["mime_type"]??""),($_GET["inline"]??"")==="1");

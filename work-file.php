<?php
require __DIR__.'/app/bootstrap.php';
require __DIR__.'/app/file_response.php';
$id=request_int('id');$pid=request_int('publication');$p=null;
if($pid){
    $q=$db->prepare('SELECT * FROM work_publications WHERE id=?');$q->execute([$pid]);$p=$q->fetch();
    if(!$p||!work_publication_entity($db,$p)||!work_publication_allowed($p)){http_response_code(404);exit;}
    if(isset($_GET['cover'])){
        $q=$db->prepare("SELECT * FROM user_files WHERE id=? AND user_id=? AND mime_type IN ('image/jpeg','image/png','image/webp','image/avif','image/gif')");$q->execute([$p['cover_id'],$p['user_id']]);$cover=$q->fetch();
        $path=$cover?managed_upload_path($config,$cover['stored_name']):null;
        if(!$path){http_response_code(404);exit;}
        mininote_send_file($path,$cover['original_name'],$cover['mime_type'],true);
    }
    if($p['kind']==='note'){
        $q=$db->prepare('SELECT 1 FROM work_notes WHERE note_id=? AND media_id=?');$q->execute([$p['entity_id'],$id]);$ok=$q->fetchColumn();
    }else $ok=(int)$p['entity_id']===$id;
    $uid=(int)$p['user_id'];
}else{
    $u=require_auth();$uid=(int)$u['id'];$ok=module_user_can($db,$uid,'files','view');
}
$m=$ok?work_media_row($db,$id,$uid):null;
if(isset($_GET['captions'])){
    if(!$m||empty($m['captions_vtt'])||!in_array($m['source'],['file','direct'],true)){http_response_code(404);exit;}
    header('Content-Type: text/vtt; charset=utf-8');
    header('Cache-Control: private, no-store');
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $m['captions_vtt'];
    exit;
}
if(!$m||$m['source']!=='file'||($p&&isset($_GET['download'])&&!(int)$p['allow_download'])){http_response_code(404);exit;}
$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$m['file_id'],$uid]);$file=$q->fetch();
$path=$file?managed_upload_path($config,$file['stored_name']):null;
if(!$path){http_response_code(404);exit;}
mininote_send_file($path,$file['original_name'],$file['mime_type'],!isset($_GET['download']));

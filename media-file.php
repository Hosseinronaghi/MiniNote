<?php
require __DIR__ . '/app/bootstrap.php';
$token=preg_replace('/[^A-Fa-f0-9]/','',(string)($_GET['token']??''));
if($token===''){http_response_code(404);exit('فایل پیدا نشد.');}
$q=$db->prepare('SELECT em.*,uf.user_id,uf.original_name,uf.stored_name,uf.mime_type FROM entity_media_links em JOIN user_files uf ON uf.id=em.file_id WHERE em.access_token=? LIMIT 1');
$q->execute([$token]);$m=$q->fetch();if(!$m){http_response_code(404);exit('فایل پیدا نشد.');}
$scope=(string)($m['access_scope']??'inherit');$allowed=false;$user=current_user();

// 1) Authenticated owner session.
if($user && media_entity_owner($db,(string)$m['entity_type'],(int)$m['entity_id'],(int)$user['id']))$allowed=true;

// 2) Short-lived signed owner ticket. This is generated in admin HTML so Android/iOS
// WebViews that omit the PHP session cookie on <img>/<audio>/<video> requests still work.
if(!$allowed){
    $owner=(int)($_GET['owner']??0);$exp=(int)($_GET['exp']??0);$sig=preg_replace('/[^A-Fa-f0-9]/','',(string)($_GET['sig']??''));
    if(media_owner_ticket_valid($token,$owner,$exp,$sig) && media_entity_owner($db,(string)$m['entity_type'],(int)$m['entity_id'],$owner))$allowed=true;
}

// 3) Public media or inherited media whose containing entity is actually public.
if(!$allowed && $scope==='public')$allowed=true;
if(!$allowed && $scope==='inherit' && media_entity_is_public($db,(string)$m['entity_type'],(int)$m['entity_id']))$allowed=true;

// 4) Active share context. Private always remains owner-only.
if(!$allowed && $scope!=='private'){
    $shareToken=preg_replace('/[^A-Za-z0-9_-]/','',(string)($_GET['share']??''));
    if($shareToken!=='' && in_array($scope,['inherit','share','public'],true))$allowed=media_entity_allowed_by_share($db,(string)$m['entity_type'],(int)$m['entity_id'],$shareToken);
}
if(!$allowed){http_response_code(403);exit('دسترسی به این رسانه مجاز نیست.');}

$path=ensure_upload_dir($config).DIRECTORY_SEPARATOR.$m['stored_name'];if(!is_file($path)){http_response_code(404);exit('فایل روی سرور موجود نیست.');}
$mime=(string)($m['mime_type']??'application/octet-stream');if($mime===''||str_contains($mime,"\r")||str_contains($mime,"\n"))$mime='application/octet-stream';
$size=(int)filesize($path);$inline=isset($_GET['inline'])&&$_GET['inline']==='1';
header('Content-Type: '.$mime);header('X-Content-Type-Options: nosniff');header('Accept-Ranges: bytes');
header("Content-Disposition: ".($inline?'inline':'attachment')."; filename*=UTF-8''".rawurlencode(safe_filename((string)$m['original_name'])));
header($scope==='public'?'Cache-Control: public, max-age=300':'Cache-Control: private, max-age=120');

// Byte-range support is important for mobile audio/video players and harmless for images.
$start=0;$end=max(0,$size-1);$status=200;
if(isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i',(string)$_SERVER['HTTP_RANGE'],$mm)){
    if($mm[1]==='' && $mm[2]!==''){$suffix=(int)$mm[2];$start=max(0,$size-$suffix);}else{$start=(int)($mm[1]!==''?$mm[1]:0);}
    if($mm[2]!=='' && $mm[1]!=='')$end=min($end,(int)$mm[2]);
    if($start>$end||$start>=$size){header('Content-Range: bytes */'.$size);http_response_code(416);exit;}
    $status=206;
}
$length=$size>0?($end-$start+1):0;if($status===206){http_response_code(206);header("Content-Range: bytes $start-$end/$size");}
header('Content-Length: '.$length);
if($_SERVER['REQUEST_METHOD']==='HEAD')exit;
$fh=fopen($path,'rb');if(!$fh){http_response_code(500);exit('خواندن فایل ممکن نیست.');}if($start>0)fseek($fh,$start);$remaining=$length;
while($remaining>0&&!feof($fh)){$chunk=fread($fh,min(1024*1024,$remaining));if($chunk===false)break;echo $chunk;$remaining-=strlen($chunk);if(connection_aborted())break;}fclose($fh);exit;

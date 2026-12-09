<?php
require __DIR__ . '/app/bootstrap.php';
$token=preg_replace('/[^A-Fa-f0-9]/','',(string)($_GET['token']??''));
if($token===''){http_response_code(404);exit('فایل پیدا نشد.');}
$q=$db->prepare('SELECT em.*,uf.user_id,uf.original_name,uf.stored_name,uf.mime_type FROM entity_media_links em JOIN user_files uf ON uf.id=em.file_id WHERE em.access_token=? LIMIT 1');
$q->execute([$token]);$m=$q->fetch();if(!$m){http_response_code(404);exit('فایل پیدا نشد.');}
$scope=(string)($m['access_scope']??'inherit');$allowed=false;$user=current_user();
$publicScopeAllowed=$scope==='public'&&media_entity_public_scope_allowed($db,(string)$m['entity_type'],(int)$m['entity_id']);
$ownerMayView=static function(int $owner)use($db,$m):bool{
    $module=module_key_for_entity_type((string)$m['entity_type']);if($owner<1||$module===null||!module_user_can($db,$owner,$module,'view'))return false;
    $q=$db->prepare('SELECT 1 FROM users WHERE id=? AND is_active=1');$q->execute([$owner]);return (bool)$q->fetchColumn();
};

// 1) Authenticated owner session.
if($user && $ownerMayView((int)$user['id']) && media_entity_owner($db,(string)$m['entity_type'],(int)$m['entity_id'],(int)$user['id']))$allowed=true;

// 2) Short-lived signed owner ticket. This is generated in admin HTML so Android/iOS
// WebViews that omit the PHP session cookie on <img>/<audio>/<video> requests still work.
if(!$allowed){
    $owner=(int)($_GET['owner']??0);$exp=(int)($_GET['exp']??0);$sig=preg_replace('/[^A-Fa-f0-9]/','',(string)($_GET['sig']??''));
    if(media_owner_ticket_valid($token,$owner,$exp,$sig) && $ownerMayView($owner) && media_entity_owner($db,(string)$m['entity_type'],(int)$m['entity_id'],$owner))$allowed=true;
}

// 3) Public media or inherited media whose containing entity is actually public.
if(!$allowed && $publicScopeAllowed)$allowed=true;
if(!$allowed && $scope==='inherit' && media_entity_is_public($db,(string)$m['entity_type'],(int)$m['entity_id']))$allowed=true;

// 4) Active share context. Private always remains owner-only.
if(!$allowed && $scope!=='private'){
    $shareToken=preg_replace('/[^A-Za-z0-9_-]/','',(string)($_GET['share']??''));
    if($shareToken!=='' && in_array($scope,['inherit','share','public'],true))$allowed=media_entity_allowed_by_share($db,(string)$m['entity_type'],(int)$m['entity_id'],$shareToken);
}
if(!$allowed){http_response_code(403);exit('دسترسی به این رسانه مجاز نیست.');}

$path=managed_upload_path($config,(string)($m['stored_name']??''));if($path===null||!is_file($path)){http_response_code(404);exit('فایل روی سرور موجود نیست.');}
require_once __DIR__.'/app/file_response.php';
mininote_send_file($path,(string)$m["original_name"],(string)($m["mime_type"]??""),($_GET["inline"]??"")==="1");

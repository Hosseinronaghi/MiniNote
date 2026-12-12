<?php
require __DIR__.'/app/bootstrap.php';

function note_html_reply(string $html): void
{
    header("Content-Security-Policy: sandbox; default-src 'none'; script-src 'none'; style-src 'self' 'unsafe-inline'; img-src data:; font-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
    header('Content-Type: text/html; charset=UTF-8');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    if(($_SERVER['REQUEST_METHOD']??'')!=='HEAD')echo $html;
    exit;
}

function note_html_preview_page(string $html): string
{
    // Standalone fallback uses the same article layout and font as the inline view.
    return '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<link rel="stylesheet" href="'.e(app_base_url().'/assets/css/app.css').'"><style>body{margin:0;padding:16px}</style>'
        .note_html_inline($html).'</html>';
}

$method=$_SERVER['REQUEST_METHOD']??'GET';
if($method==='POST'){
    $limit=ini_size_to_bytes(ini_get('post_max_size'));
    if($limit>0 && (int)($_SERVER['CONTENT_LENGTH']??0)>$limit){
        http_response_code(413);
        note_html_reply('<!doctype html><html lang="fa" dir="rtl"><meta charset="UTF-8"><p>اندازهٔ درخواست از سقف بارگذاری سرور بیشتر است.</p></html>');
    }
    verify_csrf();
    $u=require_auth();$uid=(int)$u['id'];$note=(int)($_POST['id']??0);
    if(!module_user_can($db,$uid,'notes',$note?'edit':'create')||($note&&!owned_row($db,'notes',$note,$uid))){
        http_response_code(404);exit;
    }
    try{
        [, $html]=note_html_upload($_FILES['note_html']??[],$config,false);
        if(isset($_POST['inline_preview']))note_html_reply(note_html_inline($html));
        note_html_reply(note_html_preview_page($html));
    }catch(InvalidArgumentException $e){
        http_response_code(422);
        note_html_reply('<!doctype html><html lang="fa" dir="rtl"><meta charset="UTF-8"><p>'.e($e->getMessage()).'</p></html>');
    }catch(Throwable $e){
        mininote_log_event($config,'error','HTML preview failed',['type'=>get_class($e),'detail'=>$e->getMessage()]);
        http_response_code(500);
        note_html_reply('<!doctype html><html lang="fa" dir="rtl"><meta charset="UTF-8"><p>ساخت پیش‌نمایش ناموفق بود.</p></html>');
    }
}
if(!in_array($method,['GET','HEAD'],true)){http_response_code(405);exit;}
$id=request_int('id');$allowed=false;
if(isset($_GET['publication'])){
    $p=work_publication($db,'note',$id);
    $allowed=$p&&(int)$p['id']===request_int('publication')&&work_publication_allowed($p)&&work_publication_entity($db,$p);
}elseif(isset($_GET['share'])){
    $token=is_string($_GET['share'])?$_GET['share']:'';
    $q=$db->prepare("SELECT * FROM public_shares WHERE entity_type='note' AND entity_id=? AND token=?");$q->execute([$id,$token]);$share=$q->fetch();
    $allowed=$share&&module_public_enabled($db,'notes')&&public_share_access_granted($share)&&public_entity_row($db,'note',$id,(int)$share['user_id']);
}elseif(isset($_GET['public'])){
    $q=$db->prepare('SELECT user_id FROM notes WHERE id=?');$q->execute([$id]);$uid=(int)$q->fetchColumn();
    $note=$uid?public_entity_row($db,'note',$id,$uid):null;
    $listing=$note?public_listing_row($db,$uid,'note',$id):null;
    $slug=is_string($_GET['public'])?$_GET['public']:'';
    $allowed=$note&&module_public_enabled($db,'notes')&&($listing
        ? $slug===$listing['public_slug']&&((int)$listing['is_public']===1||(!(int)$listing['private_override']&&public_section_allows_row($db,'note',$note)))
        : $slug==='note-'.$id&&public_section_allows_row($db,'note',$note));
}elseif(current_user()){
    $u=require_auth();$uid=(int)$u['id'];
    $allowed=module_user_can($db,$uid,'notes','view')&&owned_row($db,'notes',$id,$uid);
}
if(!$allowed){http_response_code(404);exit;}
$q=$db->prepare('SELECT markup FROM note_html_documents WHERE note_id=?');$q->execute([$id]);$html=$q->fetchColumn();
if($html===false){http_response_code(404);exit;}
note_html_reply(note_html_preview_page($html));

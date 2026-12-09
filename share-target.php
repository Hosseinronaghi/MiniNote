<?php
require __DIR__.'/app/bootstrap.php';
$method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
$fetchSite=strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE']??''));
$origin=trim((string)($_SERVER['HTTP_ORIGIN']??''));
// v1.6.7 — fail closed: an empty Origin header or an empty/unexpected
// Sec-Fetch-Site is rejected instead of allowed. Legitimate same-origin
// browser posts carry Origin and Sec-Fetch-Site: same-origin.
$originAllowed=false;
if($origin!==''){
    $expected=parse_url(app_base_url());$provided=parse_url($origin);
    if(is_array($expected)&&is_array($provided)){
        $expectedScheme=strtolower((string)($expected['scheme']??''));$providedScheme=strtolower((string)($provided['scheme']??''));
        $expectedPort=(int)($expected['port']??($expectedScheme==='https'?443:80));$providedPort=(int)($provided['port']??($providedScheme==='https'?443:80));
        $originAllowed=in_array($providedScheme,['http','https'],true)&&strtolower((string)($expected['host']??''))===strtolower((string)($provided['host']??''))&&$expectedScheme===$providedScheme&&$expectedPort===$providedPort;
    }
}
if($method!=='POST'||$fetchSite!=='same-origin'||!$originAllowed){
    http_response_code(403);exit('درخواست Share معتبر نیست.');
}
$user=require_auth();$uid=(int)$user['id'];
if(!module_user_can($db,$uid,'inbox','create')){http_response_code(403);exit('دسترسی ثبت در صندوق ورودی مجاز نیست.');}
$nowTs=time();$hits=array_values(array_filter((array)($_SESSION['share_target_hits']??[]),static fn($t)=>is_int($t)&&$t>$nowTs-60));
if(count($hits)>=20){http_response_code(429);exit('تعداد درخواست‌ها زیاد است.');}$hits[]=$nowTs;$_SESSION['share_target_hits']=$hits;
$title=text_substr(trim((string)($_POST['title']??'')),0,200);
$text=text_substr(trim((string)($_POST['text']??'')),0,10000);
$url=normalize_http_url((string)($_POST['url']??''));
if($title!==''||$text!==''||$url!==''){$db->prepare("INSERT INTO inbox_items(user_id,title,body,source_url,kind,status,created_at,updated_at) VALUES(?,?,?,?, 'share','new',?,?)")->execute([$uid,$title,$text,$url,now(),now()]);flash('محتوای Share شده در صندوق ورودی ذخیره شد.');}
redirect(url('inbox'));

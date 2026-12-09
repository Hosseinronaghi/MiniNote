<?php
require __DIR__ . '/app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function public_action_json(array $data, int $status=200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

$raw=(string)file_get_contents('php://input');
$data=json_decode($raw,true);
if(!is_array($data)) $data=$_POST ?: [];
$token=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??($data['_csrf']??''));
if($token==='' || !hash_equals($_SESSION['csrf']??'', $token)) public_action_json(['ok'=>false,'error'=>'نشست صفحه منقضی شده؛ صفحه را تازه‌سازی کن.'],419);
if((string)($data['action']??'')!=='link_metadata') public_action_json(['ok'=>false,'error'=>'عملیات نامعتبر است.'],400);
if(!module_public_enabled($db,'links'))public_action_json(['ok'=>false,'error'=>'بخش پیوندهای عمومی غیرفعال است.'],403);

// Lightweight per-session rate limit for public metadata lookups.
$now=time();
$hits=array_values(array_filter((array)($_SESSION['public_meta_hits']??[]), static fn($t)=>is_int($t)&&$t>$now-600));
if(count($hits)>=12) public_action_json(['ok'=>false,'error'=>'تعداد بررسی‌ها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.'],429);
$hits[]=$now; $_SESSION['public_meta_hits']=$hits;
$client=(string)($_SERVER['REMOTE_ADDR']??'unknown');
if(security_attempt_limited($db,$config,'public_metadata',$client,12,12,600))public_action_json(['ok'=>false,'error'=>'تعداد بررسی‌ها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.'],429);
security_record_attempt($db,$config,'public_metadata',$client,false);

$url=normalize_http_url((string)($data['url']??''));
if($url==='') public_action_json(['ok'=>false,'error'=>'یک آدرس معتبر وارد کن.'],400);
$meta=fetch_link_metadata($url,8);
if(empty($meta['ok'])) public_action_json(['ok'=>false,'error'=>(string)($meta['error']??'دریافت اطلاعات سایت ناموفق بود.')],422);
public_action_json($meta);

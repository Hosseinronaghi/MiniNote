<?php
require __DIR__ . '/app/bootstrap.php';
$user = require_auth();
$uid = (int)$user['id'];
if(!module_user_can($db,$uid,'links','view')){
    http_response_code(403);
    exit('دسترسی به پیوندها مجاز نیست.');
}
$id = max(0, (int)($_GET['id'] ?? 0));
$stmt = $db->prepare('SELECT id,url FROM links WHERE id=? AND user_id=?');
$stmt->execute([$id,$uid]);
$link = $stmt->fetch();
if (!$link) {
    http_response_code(404);
    exit('پیوند پیدا نشد.');
}
$target = normalize_http_url((string)$link['url']);
if ($target === '') {
    http_response_code(400);
    exit('آدرس پیوند معتبر نیست.');
}
$db->prepare('UPDATE links SET click_count=click_count+1,last_opened_at=? WHERE id=? AND user_id=?')->execute([now(),$id,$uid]);
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Location: ' . $target, true, 302);
exit;

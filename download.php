<?php
require __DIR__ . '/app/bootstrap.php';
$user = require_auth();
$uid = (int)$user['id'];
$id = max(0, (int)($_GET['id'] ?? 0));
$source=(string)($_GET['source']??'project');
if($source==='library'){
    $stmt=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$stmt->execute([$id,$uid]);$file=$stmt->fetch();
}else{
    $stmt=$db->prepare('SELECT pf.*,p.user_id FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.id=?');$stmt->execute([$id]);$file=$stmt->fetch();
    if($file && (int)$file['user_id']!==$uid)$file=false;
}
if (!$file) { http_response_code(404); exit('فایل پیدا نشد.'); }
$path = ensure_upload_dir($config) . DIRECTORY_SEPARATOR . $file['stored_name'];
if (!is_file($path)) { http_response_code(404); exit('فایل روی سرور موجود نیست.'); }
$name = safe_filename($file['original_name']);
$mime=(string)($file['mime_type']??'application/octet-stream');
if($mime===''||str_contains($mime,"\r")||str_contains($mime,"\n"))$mime='application/octet-stream';
header('Content-Type: '.$mime);
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($path));
$inline=isset($_GET['inline']) && $_GET['inline']==='1';
header("Content-Disposition: ".($inline?'inline':'attachment')."; filename*=UTF-8''" . rawurlencode($name));
header('Cache-Control: private, no-store');
readfile($path);
exit;

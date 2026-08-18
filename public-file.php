<?php
require __DIR__ . '/app/bootstrap.php';
$name='';$path='';$mime='application/octet-stream';
$manual=trim((string)($_GET['manual']??''));
if($manual!==''){
    $manual=str_replace('\\','/',rawurldecode($manual));
    $manual=ltrim($manual,'/');
    if($manual===''||str_contains($manual,'../')||str_starts_with($manual,'../')){http_response_code(404);exit('فایل پیدا نشد.');}
    $dir=ensure_public_files_dir($config);$candidate=$dir.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$manual);
    $ext=strtolower((string)pathinfo($manual,PATHINFO_EXTENSION));
    if($manual===''||in_array($ext,blocked_upload_extensions(),true)||!is_file($candidate)){http_response_code(404);exit('فایل پیدا نشد.');}
    $name=basename($manual);$path=$candidate;$mime=(string)(function_exists('mime_content_type')?@mime_content_type($candidate):'application/octet-stream');
}else{
    $token=preg_replace('/[^A-Za-z0-9_-]/','',(string)($_GET['token']??''));
    if($token===''){http_response_code(404);exit('فایل پیدا نشد.');}
    $q=$db->prepare("SELECT uf.*, 'library' source FROM user_files uf WHERE uf.share_token=? AND uf.visibility IN ('share','public') LIMIT 1");$q->execute([$token]);$f=$q->fetch();
    if(!$f){$q=$db->prepare("SELECT pf.*, 'project' source FROM project_files pf WHERE pf.share_token=? AND pf.visibility IN ('share','public') LIMIT 1");$q->execute([$token]);$f=$q->fetch();}
    if(!$f){http_response_code(404);exit('فایل پیدا نشد.');}
    $name=(string)$f['original_name'];$path=ensure_upload_dir($config).DIRECTORY_SEPARATOR.$f['stored_name'];$mime=(string)($f['mime_type']??$mime);
}
if(!is_file($path)){http_response_code(404);exit('فایل روی سرور موجود نیست.');}
if($mime===''||str_contains($mime,"\r")||str_contains($mime,"\n"))$mime='application/octet-stream';
header('Content-Type: '.$mime);header('X-Content-Type-Options: nosniff');header('Content-Length: '.filesize($path));
$inline=isset($_GET['inline']) && $_GET['inline']==='1';
header("Content-Disposition: ".($inline?'inline':'attachment')."; filename*=UTF-8''".rawurlencode(safe_filename($name)));header('Cache-Control: public, max-age=300');readfile($path);exit;

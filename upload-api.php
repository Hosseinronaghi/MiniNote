<?php
require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function upload_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function upload_csrf_or_fail(): void
{
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        upload_json(['ok'=>false,'error'=>'نشست امنیتی منقضی شده است؛ صفحه را تازه‌سازی کن.'], 403);
    }
}

function upload_body_json(): array
{
    $raw = (string)file_get_contents('php://input');
    if ($raw === '') return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function upload_chunk_dir(array $config): string
{
    $dir = (string)($config['chunk_path'] ?? (($config['data_path'] ?? dirname(__DIR__)) . '/temp/chunks'));
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        upload_json(['ok'=>false,'error'=>'پوشه موقت آپلود روی سرور قابل ساخت نیست.'], 500);
    }
    if (!is_writable($dir)) upload_json(['ok'=>false,'error'=>'پوشه موقت آپلود روی سرور قابل نوشتن نیست.'], 500);
    return $dir;
}

function upload_cleanup_stale(string $dir): void
{
    $cutoff = time() - 86400;
    foreach (glob($dir . '/*.part') ?: [] as $file) {
        if (is_file($file) && (int)@filemtime($file) < $cutoff) @unlink($file);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') upload_json(['ok'=>false,'error'=>'روش درخواست نامعتبر است.'], 405);
upload_csrf_or_fail();
$user = require_auth();
$uid = (int)$user['id'];
$action = (string)($_GET['action'] ?? '');
$chunkDir = upload_chunk_dir($config);

if ($action === 'init') {
    upload_cleanup_stale($chunkDir);
    $data = upload_body_json();
    $kind = (string)($data['kind'] ?? '');
    $filename = safe_filename((string)($data['filename'] ?? ''));
    $size = max(0, (int)($data['size'] ?? 0));
    $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
    if (!in_array($kind, ['project','bookmarks'], true)) upload_json(['ok'=>false,'error'=>'نوع آپلود نامعتبر است.'], 400);
    if ($size <= 0) upload_json(['ok'=>false,'error'=>'فایل خالی است.'], 400);

    if ($kind === 'project') {
        $projectId = (int)($fields['project_id'] ?? 0);
        if (!$projectId || !owned_row($db, 'projects', $projectId, $uid)) upload_json(['ok'=>false,'error'=>'پروژه معتبر نیست.'], 403);
        $max = max(1, (int)($config['max_project_file_mb'] ?? $config['max_project_zip_mb'] ?? 100)) * 1024 * 1024;
        $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION)); if($ext==='' || in_array($ext,blocked_upload_extensions(),true) || !in_array($ext,allowed_upload_extensions(),true)) upload_json(['ok'=>false,'error'=>'این نوع فایل مجاز نیست.'],400);
    } else {
        $max = max(1, (int)($config['max_bookmarks_file_mb'] ?? 16)) * 1024 * 1024;
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['json','html','htm'], true)) upload_json(['ok'=>false,'error'=>'فایل Bookmark باید JSON یا HTML باشد.'], 400);
    }
    if ($size > $max) upload_json(['ok'=>false,'error'=>'حجم فایل از سقف برنامه ('.format_bytes($max).') بیشتر است.'], 413);

    $id = bin2hex(random_bytes(20));
    $path = $chunkDir . '/' . $id . '.part';
    $fh = @fopen($path, 'xb');
    if (!$fh) upload_json(['ok'=>false,'error'=>'فایل موقت آپلود روی سرور ساخته نشد.'], 500);
    fclose($fh);
    @chmod($path, 0600);
    $_SESSION['chunk_uploads'][$id] = [
        'uid'=>$uid,'kind'=>$kind,'filename'=>$filename,'size'=>$size,'received'=>0,'next_index'=>0,
        'fields'=>$fields,'created'=>time(),'path'=>$path,
    ];
    session_write_close();
    upload_json(['ok'=>true,'upload_id'=>$id,'chunk_size'=>196608]);
}

$id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
$meta = $_SESSION['chunk_uploads'][$id] ?? null;
if (!$meta || (int)($meta['uid'] ?? 0) !== $uid) upload_json(['ok'=>false,'error'=>'آپلود پیدا نشد یا منقضی شده است.'], 404);
$path = (string)($meta['path'] ?? '');
if ($path === '' || !is_file($path)) upload_json(['ok'=>false,'error'=>'فایل موقت آپلود پیدا نشد.'], 404);

if ($action === 'chunk') {
    $index = (int)($_GET['index'] ?? -1);
    if ($index !== (int)$meta['next_index']) upload_json(['ok'=>false,'error'=>'ترتیب قطعه‌های فایل به‌هم خورده است.'], 409);
    $raw = (string)file_get_contents('php://input');
    $len = strlen($raw);
    if ($len <= 0 || $len > 262144) upload_json(['ok'=>false,'error'=>'اندازه قطعه آپلود نامعتبر است.'], 400);
    $newTotal = (int)$meta['received'] + $len;
    if ($newTotal > (int)$meta['size']) upload_json(['ok'=>false,'error'=>'حجم داده دریافتی از فایل اصلی بیشتر شده است.'], 400);
    $written = @file_put_contents($path, $raw, FILE_APPEND | LOCK_EX);
    if ($written !== $len) upload_json(['ok'=>false,'error'=>'نوشتن قطعه فایل روی دیسک سرور ناموفق بود.'], 500);
    $_SESSION['chunk_uploads'][$id]['received'] = $newTotal;
    $_SESSION['chunk_uploads'][$id]['next_index'] = $index + 1;
    session_write_close();
    upload_json(['ok'=>true,'received'=>$newTotal,'total'=>(int)$meta['size']]);
}

if ($action === 'finalize') {
    if ((int)$meta['received'] !== (int)$meta['size'] || (int)@filesize($path) !== (int)$meta['size']) {
        upload_json(['ok'=>false,'error'=>'فایل کامل به سرور نرسیده است؛ دوباره تلاش کن.'], 409);
    }
    $kind = (string)$meta['kind'];
    $fields = is_array($meta['fields'] ?? null) ? $meta['fields'] : [];
    try {
        if ($kind === 'project') {
            $projectId = (int)($fields['project_id'] ?? 0);
            if (!owned_row($db, 'projects', $projectId, $uid)) throw new RuntimeException('پروژه دیگر در دسترس نیست.');
            $info=validate_managed_upload($path,(string)$meta['filename']);
            $dir = ensure_upload_dir($config);
            $stored = bin2hex(random_bytes(18)) . '.' . $info['ext'];
            $dest = $dir . DIRECTORY_SEPARATOR . $stored;
            if (!@rename($path, $dest)) {
                if (!@copy($path, $dest) || !@unlink($path)) throw new RuntimeException('انتقال فایل نهایی به پوشه پروژه انجام نشد.');
            }
            @chmod($dest, 0600);
            $db->beginTransaction();
            try {
                $db->prepare('INSERT INTO project_files(project_id,original_name,stored_name,file_size,file_ext,mime_type,version_label,note,created_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([
                    $projectId,(string)$meta['filename'],$stored,(int)$meta['size'],$info['ext'],$info['mime'],trim((string)($fields['version_label']??'')),trim((string)($fields['file_note']??'')),now()
                ]);
                $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                @unlink($dest);
                throw $e;
            }
            unset($_SESSION['chunk_uploads'][$id]);
            flash('فایل پروژه با موفقیت ثبت شد ('.format_bytes((int)$meta['size']).').');
            upload_json(['ok'=>true,'redirect'=>url('project',['id'=>$projectId])]);
        }

        $contents = (string)@file_get_contents($path);
        if ($contents === '') throw new RuntimeException('فایل Bookmark قابل خواندن نیست.');
        $parsed = parse_bookmark_file($contents, (string)$meta['filename']);
        $analysisOnly = (($fields['import_mode'] ?? 'import') === 'analyze');
        $report = import_bookmark_items($db,$uid,$parsed['items'],$parsed['source'],[
            'preserve_folders'=>!empty($fields['preserve_folders']),
            'folder_prefix'=>trim((string)($fields['folder_prefix']??'')),
            'clean_tracking'=>!empty($fields['clean_tracking']),
            'auto_classify'=>!empty($fields['auto_classify']),
            'analysis_only'=>$analysisOnly,
        ]);
        $_SESSION['import_report'] = $report;
        unset($_SESSION['chunk_uploads'][$id]);
        @unlink($path);
        if ($analysisOnly) flash('تحلیل فایل انجام شد؛ چیزی وارد نشد.');
        else flash($report['new'].' پیوند جدید وارد شد؛ '.$report['duplicates'].' مورد تکراری رد شد و '.$report['tracking_cleaned'].' URL پاک‌سازی شد.');
        upload_json(['ok'=>true,'redirect'=>url('links')]);
    } catch (Throwable $e) {
        @unlink($path);
        unset($_SESSION['chunk_uploads'][$id]);
        upload_json(['ok'=>false,'error'=>'پردازش فایل ناموفق بود: '.$e->getMessage()], 500);
    }
}

if ($action === 'cancel') {
    @unlink($path);
    unset($_SESSION['chunk_uploads'][$id]);
    upload_json(['ok'=>true]);
}

upload_json(['ok'=>false,'error'=>'عملیات آپلود نامعتبر است.'], 400);

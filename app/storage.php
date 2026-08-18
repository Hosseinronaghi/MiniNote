<?php

function storage_path_inside(string $path, string $root): bool
{
    $path = str_replace('\\', '/', rtrim($path, '/\\'));
    $root = str_replace('\\', '/', rtrim($root, '/\\'));
    if ($path === '' || $root === '') return false;
    return $path === $root || str_starts_with($path . '/', $root . '/');
}

function storage_fatal(string $title, string $message, array $details = []): never
{
    http_response_code(500);
    $esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$esc($title).'</title><style>@import url("https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800;900&display=swap");:root{font-family:Vazirmatn,Tahoma,Arial,sans-serif;color-scheme:light}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f5f6f8;color:#1d2027}.box{width:min(720px,calc(100% - 32px));background:#fff;border:1px solid #e7e9ee;border-radius:22px;padding:30px;box-shadow:0 24px 70px rgba(30,36,50,.08)}h1{font-size:22px;margin:0 0 10px}p{color:#69717f;line-height:1.9}.details{margin-top:18px;padding:14px 16px;border-radius:14px;background:#f6f7fa;display:grid;gap:8px}.details div{display:grid;grid-template-columns:130px 1fr;gap:12px}.details b{font-size:12px}.details code{direction:ltr;text-align:left;word-break:break-all;color:#5a54e8}small{display:block;margin-top:18px;color:#8b919b;line-height:1.8}</style></head><body><main class="box"><h1>'.$esc($title).'</h1><p>'.$esc($message).'</p>';
    if ($details) {
        echo '<div class="details">';
        foreach ($details as $k => $v) echo '<div><b>'.$esc($k).'</b><code>'.$esc($v).'</code></div>';
        echo '</div>';
    }
    echo '<small>اگر هاست اجازه ساخت پوشه بیرون از public_html را نمی‌دهد، مسیر دلخواه را با متغیر محیطی MININOTE_DATA_PATH مشخص کن.</small></main></body></html>';
    exit;
}

function ensure_private_dir(string $path): void
{
    if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('ساخت پوشه ممکن نیست: ' . $path);
    }
    @chmod($path, 0700);
    if (!is_writable($path)) throw new RuntimeException('پوشه قابل نوشتن نیست: ' . $path);
}

function storage_copy_tree(string $source, string $destination): int
{
    if (!is_dir($source)) return 0;
    ensure_private_dir($destination);
    $moved = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $rel = substr($item->getPathname(), strlen(rtrim($source, '/\\')) + 1);
        $target = rtrim($destination, '/\\') . DIRECTORY_SEPARATOR . $rel;
        if ($item->isDir()) {
            ensure_private_dir($target);
            continue;
        }
        ensure_private_dir(dirname($target));
        if (!is_file($target)) {
            if (!@copy($item->getPathname(), $target)) throw new RuntimeException('انتقال فایل قدیمی ناموفق بود: ' . $rel);
            if (@filesize($target) !== @filesize($item->getPathname())) {
                @unlink($target);
                throw new RuntimeException('اعتبارسنجی فایل منتقل‌شده ناموفق بود: ' . $rel);
            }
        }
        @chmod($target, 0600);
        $moved++;
    }
    return $moved;
}

function storage_remove_tree_files(string $source): void
{
    if (!is_dir($source)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        if ($item->isDir()) @rmdir($path);
        else @unlink($path);
    }
}

function migrate_legacy_storage(array $config): array
{
    $legacy = rtrim((string)($config['legacy_storage_path'] ?? ''), '/\\');
    $targetDb = (string)$config['db_path'];
    $targetUploads = (string)$config['upload_path'];
    $report = ['database' => false, 'uploads' => 0];
    if ($legacy === '' || !is_dir($legacy)) return $report;

    $legacyDb = $legacy . '/app.sqlite';
    if (is_file($legacyDb) && !is_file($targetDb)) {
        ensure_private_dir(dirname($targetDb));
        $ok = false;
        try {
            $legacyPdo = new PDO('sqlite:' . $legacyDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $legacyPdo->exec('PRAGMA wal_checkpoint(FULL)');
            $quoted = "'" . str_replace("'", "''", $targetDb) . "'";
            $legacyPdo->exec('VACUUM INTO ' . $quoted);
            $legacyPdo = null;
            $ok = is_file($targetDb) && (int)@filesize($targetDb) > 0;
        } catch (Throwable $e) {
            // Fallback for older SQLite builds without VACUUM INTO.
            if (@copy($legacyDb, $targetDb)) {
                $ok = (int)@filesize($legacyDb) === (int)@filesize($targetDb);
            }
        }
        if (!$ok) {
            @unlink($targetDb);
            throw new RuntimeException('انتقال دیتابیس فعلی به فضای امن انجام نشد. فایل قدیمی دست‌نخورده باقی ماند.');
        }
        @chmod($targetDb, 0600);
        // Only remove legacy DB after a verified destination exists.
        @unlink($legacyDb);
        @unlink($legacyDb . '-wal');
        @unlink($legacyDb . '-shm');
        $report['database'] = true;
    }

    $legacyUploads = $legacy . '/uploads';
    if (is_dir($legacyUploads)) {
        $report['uploads'] = storage_copy_tree($legacyUploads, $targetUploads);
        // Destination copies have been size-verified; remove public-web-root originals.
        storage_remove_tree_files($legacyUploads);
        @rmdir($legacyUploads);
    }

    // Chunks are disposable; never migrate stale temporary uploads.
    $legacyChunks = $legacy . '/chunks';
    if (is_dir($legacyChunks)) {
        storage_remove_tree_files($legacyChunks);
        @rmdir($legacyChunks);
    }

    if ($report['database'] || $report['uploads']) {
        @file_put_contents($legacy . '/MIGRATED.txt', "Private data moved outside the web root by MiniNote 1.2.3.\n");
    }
    return $report;
}

function prepare_storage_or_exit(array $config): void
{
    try {
        foreach (['data_path','db_path','upload_path','chunk_path','backup_path','log_path'] as $key) {
            if (empty($config[$key])) throw new RuntimeException('مسیر تنظیم نشده است: ' . $key);
        }
        $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? (realpath((string)$_SERVER['DOCUMENT_ROOT']) ?: (string)$_SERVER['DOCUMENT_ROOT']) : '';
        if ($docRoot !== '' && storage_path_inside((string)$config['data_path'], $docRoot)) {
            throw new RuntimeException('مسیر داده‌ها داخل public_html / Web Root قرار گرفته است. برای امنیت، MININOTE_DATA_PATH را به پوشه‌ای بیرون از مسیر عمومی وب تغییر بده.');
        }
        ensure_private_dir((string)$config['data_path']);
        ensure_private_dir(dirname((string)$config['db_path']));
        ensure_private_dir((string)$config['upload_path']);
        ensure_private_dir((string)$config['chunk_path']);
        ensure_private_dir((string)$config['backup_path']);
        ensure_private_dir((string)$config['log_path']);

        $report = migrate_legacy_storage($config);
        if (($report['database'] ?? false) || ($report['uploads'] ?? 0) > 0) {
            $_SESSION['flash'] = [
                'message' => 'داده‌های خصوصی به مسیر امن خارج از public_html منتقل شدند'.(($report['uploads'] ?? 0) ? '؛ '.(int)$report['uploads'].' فایل پروژه نیز منتقل شد.' : '.'),
                'type' => 'success',
            ];
        }
    } catch (Throwable $e) {
        storage_fatal('فضای امن برنامه آماده نشد', $e->getMessage(), [
            'Data path' => $config['data_path'] ?? '',
            'Database' => $config['db_path'] ?? '',
            'Uploads' => $config['upload_path'] ?? '',
        ]);
    }
}

function storage_status(array $config): array
{
    $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? (realpath((string)$_SERVER['DOCUMENT_ROOT']) ?: (string)$_SERVER['DOCUMENT_ROOT']) : '';
    $data = (string)($config['data_path'] ?? '');
    $legacy = rtrim((string)($config['legacy_storage_path'] ?? ''), '/\\');
    return [
        'data_path' => $data,
        'db_path' => (string)($config['db_path'] ?? ''),
        'upload_path' => (string)($config['upload_path'] ?? ''),
        'outside_webroot' => $docRoot === '' ? true : !storage_path_inside($data, $docRoot),
        'writable' => is_dir($data) && is_writable($data),
        'legacy_database_exists' => $legacy !== '' && is_file($legacy . '/app.sqlite'),
        'legacy_uploads_exist' => $legacy !== '' && is_dir($legacy . '/uploads') && count(glob($legacy . '/uploads/*') ?: []) > 0,
    ];
}


function ensure_public_files_dir(array $config): string
{
    // Public/manual files intentionally live under /work/files-storage for fast direct media delivery.
    // Project files and files marked private/sensitive stay in the private data path.
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'files-storage';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('ساخت پوشه files-storage ممکن نیست.');
    @chmod($dir,0755);
    return $dir;
}

function public_manual_files(array $config): array
{
    try { $dir=ensure_public_files_dir($config); } catch (Throwable $e) { return []; }
    $rows=[];
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));
    foreach($it as $item){
        if(!$item->isFile()) continue;
        $name=$item->getFilename(); if(str_starts_with($name,'.')) continue;
        $path=$item->getPathname();$ext=strtolower((string)pathinfo($name,PATHINFO_EXTENSION));
        if(in_array($ext,blocked_upload_extensions(),true)) continue;
        $relative=str_replace('\\','/',substr($path,strlen(rtrim($dir,'/\\'))+1));
        $folder=dirname($relative); if($folder==='.')$folder='';
        $topic=$folder!=='' ? explode('/',$folder)[0] : file_category_from_ext($ext);
        $rows[]=['name'=>$name,'relative'=>$relative,'folder'=>$folder,'topic'=>$topic,'device'=>infer_manual_file_device($name,$relative),'ext'=>$ext,'size'=>(int)@filesize($path),'mtime'=>(int)@filemtime($path),'path'=>$path,'category'=>file_category_from_ext($ext)];
    }
    usort($rows,static fn($a,$b)=>strnatcasecmp((string)$a['relative'],(string)$b['relative']));
    return $rows;
}

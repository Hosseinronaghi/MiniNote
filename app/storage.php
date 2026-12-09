<?php

function storage_path_inside(string $path, string $root): bool
{
    $path = str_replace('\\', '/', rtrim($path, '/\\'));
    $root = str_replace('\\', '/', rtrim($root, '/\\'));
    if(DIRECTORY_SEPARATOR==='\\'){$path=strtolower($path);$root=strtolower($root);}
    if ($path === '' || $root === '') return false;
    return $path === $root || str_starts_with($path . '/', $root . '/');
}

function storage_fatal(string $title, string $message, array $details = []): void
{
    http_response_code(500);
    $esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$esc($title).'</title><style>/* self-contained: system font stack, no external fetch */:root{font-family:Vazirmatn,Tahoma,Arial,sans-serif;color-scheme:light}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f5f6f8;color:#1d2027}.box{width:min(720px,calc(100% - 32px));background:#fff;border:1px solid #e7e9ee;border-radius:22px;padding:30px;box-shadow:0 24px 70px rgba(30,36,50,.08)}h1{font-size:22px;margin:0 0 10px}p{color:#69717f;line-height:1.9}.details{margin-top:18px;padding:14px 16px;border-radius:14px;background:#f6f7fa;display:grid;gap:8px}.details div{display:grid;grid-template-columns:130px 1fr;gap:12px}.details b{font-size:12px}.details code{direction:ltr;text-align:left;word-break:break-all;color:#5a54e8}small{display:block;margin-top:18px;color:#8b919b;line-height:1.8}</style></head><body><main class="box"><h1>'.$esc($title).'</h1><p>'.$esc($message).'</p>';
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
        if ($item->isLink()) continue;
        $rel = substr($item->getPathname(), strlen(rtrim($source, '/\\')) + 1);
        $target = rtrim($destination, '/\\') . DIRECTORY_SEPARATOR . $rel;
        if ($item->isDir()) {
            ensure_private_dir($target);
            continue;
        }
        ensure_private_dir(dirname($target));
        if(is_link($target)) throw new RuntimeException('مقصد انتقال فایل قدیمی Symlink است: '.$rel);
        if (!is_file($target)) {
            if (!@copy($item->getPathname(), $target)) throw new RuntimeException('انتقال فایل قدیمی ناموفق بود: ' . $rel);
            if (@filesize($target) !== @filesize($item->getPathname()) || !hash_equals((string)@hash_file('sha256',$target),(string)@hash_file('sha256',$item->getPathname()))) {
                @unlink($target);
                throw new RuntimeException('اعتبارسنجی فایل منتقل‌شده ناموفق بود: ' . $rel);
            }
        } elseif (@filesize($target) !== @filesize($item->getPathname()) || !hash_equals((string)@hash_file('sha256',$target),(string)@hash_file('sha256',$item->getPathname()))) {
            throw new RuntimeException('فایل هم‌نام متفاوت در فضای خصوصی وجود دارد: '.$rel);
        }
        @chmod($target, 0600);
        $moved++;
    }
    return $moved;
}

function storage_migrate_runtime_tree(string $source, string $destination, array $preserveRootFiles = []): int
{
    $source=rtrim($source,'/\\');$destination=rtrim($destination,'/\\');
    if($source===''||!is_dir($source)||storage_path_inside($source,$destination)||storage_path_inside($destination,$source)) return 0;
    ensure_private_dir($destination);$copied=0;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($it as$item){
        if($item->isLink()) continue;
        $rel=str_replace('\\','/',substr($item->getPathname(),strlen($source)+1));
        if($rel===''||in_array($rel,$preserveRootFiles,true)) continue;
        $target=$destination.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);
        if($item->isDir()){ensure_private_dir($target);continue;}
        ensure_private_dir(dirname($target));
        if(is_file($target)){
            if((int)@filesize($target)!==(int)$item->getSize() || !hash_equals((string)@hash_file('sha256',$target),(string)@hash_file('sha256',$item->getPathname())))
                throw new RuntimeException('فایل هم‌نام متفاوت در فضای خصوصی وجود دارد: '.$rel);
        }elseif(!@copy($item->getPathname(),$target)) throw new RuntimeException('انتقال فایل قدیمی ناموفق بود: '.$rel);
        @chmod($target,0600);
        if(!@unlink($item->getPathname())) throw new RuntimeException('نسخه قدیمی داخل Web Root پاک نشد: '.$rel);
        $copied++;
    }
    $dirs=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($dirs as$item) if($item->isDir()&&!$item->isLink()) @rmdir($item->getPathname());
    return $copied;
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
        $ok = false;$checkpointed=false;
        try {
            $legacyPdo = new PDO('sqlite:' . $legacyDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $legacyPdo->exec('PRAGMA wal_checkpoint(FULL)');
            $checkpointed=true;
            $quoted = "'" . str_replace("'", "''", $targetDb) . "'";
            $legacyPdo->exec('VACUUM INTO ' . $quoted);
            $legacyPdo = null;
            $ok = is_file($targetDb) && (int)@filesize($targetDb) > 0;
        } catch (Throwable $e) {
            // Fallback for older SQLite builds without VACUUM INTO.
            $legacyPdo=null;
            $wal=$legacyDb.'-wal';
            if($checkpointed||!is_file($wal)||(int)@filesize($wal)===0){
                if (@copy($legacyDb, $targetDb)) {
                    $ok = (int)@filesize($legacyDb) === (int)@filesize($targetDb) && hash_equals((string)@hash_file('sha256',$legacyDb),(string)@hash_file('sha256',$targetDb));
                }
            }
        }
        if($ok){try{$check=new PDO('sqlite:'.$targetDb,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$result=(string)$check->query('PRAGMA quick_check')->fetchColumn();$check=null;$ok=strtolower($result)==='ok';}catch(Throwable $e){$ok=false;}}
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
        foreach (['data_path','db_path','upload_path','chunk_path','backup_path','log_path','public_file_path','plugin_path'] as $key) {
            if (empty($config[$key])) throw new RuntimeException('مسیر تنظیم نشده است: ' . $key);
        }
        $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? (realpath((string)$_SERVER['DOCUMENT_ROOT']) ?: (string)$_SERVER['DOCUMENT_ROOT']) : '';
        if ($docRoot !== '' && storage_path_inside((string)$config['data_path'], $docRoot)) {
            throw new RuntimeException('مسیر داده‌ها داخل public_html / Web Root قرار گرفته است. برای امنیت، MININOTE_DATA_PATH را به پوشه‌ای بیرون از مسیر عمومی وب تغییر بده.');
        }
        if($docRoot!=='')foreach(['db_path','upload_path','chunk_path','backup_path','log_path','public_file_path','plugin_path']as$key){
            $path=$key==='db_path'?dirname((string)$config[$key]):(string)$config[$key];
            if(storage_path_inside($path,$docRoot))throw new RuntimeException('مسیر خصوصی '.$key.' داخل Web Root قرار گرفته است.');
        }
        ensure_private_dir((string)$config['data_path']);
        ensure_private_dir(dirname((string)$config['db_path']));
        ensure_private_dir((string)$config['upload_path']);
        ensure_private_dir((string)$config['chunk_path']);
        ensure_private_dir((string)$config['backup_path']);
        ensure_private_dir((string)$config['log_path']);
        ensure_private_dir((string)$config['public_file_path']);
        ensure_private_dir((string)$config['plugin_path']);
        $dbPath=(string)$config['db_path'];
        if(is_link($dbPath)||(file_exists($dbPath)&&!is_file($dbPath)))throw new RuntimeException('مسیر دیتابیس نباید Symlink یا فایل ویژه باشد.');
        $privateRoots=['database'=>realpath(dirname($dbPath)),'uploads'=>realpath((string)$config['upload_path']),'chunks'=>realpath((string)$config['chunk_path']),'backups'=>realpath((string)$config['backup_path']),'logs'=>realpath((string)$config['log_path']),'public_files'=>realpath((string)$config['public_file_path']),'plugins'=>realpath((string)$config['plugin_path'])];
        foreach($privateRoots as$name=>$root)if($root===false)throw new RuntimeException('مسیر خصوصی قابل Resolve نیست: '.$name);
        $rootNames=array_keys($privateRoots);for($i=0;$i<count($rootNames);$i++)for($j=$i+1;$j<count($rootNames);$j++){$a=$rootNames[$i];$b=$rootNames[$j];if(storage_path_inside((string)$privateRoots[$a],(string)$privateRoots[$b])||storage_path_inside((string)$privateRoots[$b],(string)$privateRoots[$a]))throw new RuntimeException('مسیرهای خصوصی نباید روی هم قرار بگیرند: '.$a.' / '.$b);}
        if($docRoot!==''){
            $docReal=realpath($docRoot)?:$docRoot;
            foreach(['data_path','upload_path','chunk_path','backup_path','log_path','public_file_path','plugin_path']as$key){$real=realpath((string)$config[$key]);if($real===false)throw new RuntimeException('مسیر خصوصی قابل Resolve نیست: '.$key);if(storage_path_inside($real,$docReal))throw new RuntimeException('مسیر واقعی '.$key.' از طریق Symlink داخل Web Root قرار گرفته است.');}
            $dbDirReal=realpath(dirname((string)$config['db_path']));if($dbDirReal===false||storage_path_inside($dbDirReal,$docReal))throw new RuntimeException('مسیر واقعی دیتابیس داخل Web Root قرار گرفته است.');
        }

        $report = migrate_legacy_storage($config);
        $report['public_files']=storage_migrate_runtime_tree((string)($config['legacy_public_file_path']??''),(string)$config['public_file_path'],['.htaccess','README.txt']);
        $report['plugins']=storage_migrate_runtime_tree((string)($config['legacy_plugin_path']??''),(string)$config['plugin_path'],['.htaccess','README.md']);
        if (($report['database'] ?? false) || ($report['uploads'] ?? 0) > 0 || $report['public_files']>0 || $report['plugins']>0) {
            $_SESSION['flash'] = [
                'message' => 'داده‌های اجرایی به مسیر امن خارج از public_html منتقل شدند'.(($report['uploads'] ?? 0) ? '؛ '.(int)$report['uploads'].' فایل پروژه' : '').($report['public_files'] ? '؛ '.$report['public_files'].' فایل عمومی' : '').($report['plugins'] ? '؛ '.$report['plugins'].' فایل افزونه' : '').'.',
                'type' => 'success',
            ];
        }
    } catch (Throwable $e) {
        @error_log('MiniNote secure-storage initialization failed: '.$e->getMessage());
        storage_fatal('فضای امن برنامه آماده نشد', 'راه‌اندازی فضای خصوصی ناموفق بود. مسیرها و مجوزهای MININOTE_DATA_PATH را در گزارش خطای خصوصی سرور بررسی کن.');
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
        'public_file_path' => (string)($config['public_file_path'] ?? ''),
        'plugin_path' => (string)($config['plugin_path'] ?? ''),
        'outside_webroot' => $docRoot === '' ? true : !storage_path_inside($data, $docRoot),
        'writable' => is_dir($data) && is_writable($data),
        'legacy_database_exists' => $legacy !== '' && is_file($legacy . '/app.sqlite'),
        'legacy_uploads_exist' => $legacy !== '' && is_dir($legacy . '/uploads') && count(glob($legacy . '/uploads/*') ?: []) > 0,
    ];
}


function ensure_public_files_dir(array $config): string
{
    // Manual public files are still public through public-file.php, but their
    // bytes stay outside the web root so HTML/SVG cannot execute by direct URL.
    $dir = (string)($config['public_file_path'] ?? '');
    if($dir==='') throw new RuntimeException('مسیر فایل‌های عمومی تنظیم نشده است.');
    ensure_private_dir($dir);
    return $dir;
}

function public_manual_file_path(array $config,string $relative): ?string
{
    $relative=str_replace('\\','/',rawurldecode($relative));
    if($relative===''||str_starts_with($relative,'/')||str_contains($relative,"\0")) return null;
    $parts=explode('/',$relative);
    foreach($parts as$part) if($part===''||$part==='.'||$part==='..'||str_starts_with($part,'.')) return null;
    $root=realpath(ensure_public_files_dir($config));
    if($root===false) return null;
    $candidate=realpath($root.DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR,$parts));
    if($candidate===false||!is_file($candidate)||!storage_path_inside($candidate,$root)) return null;
    return $candidate;
}

function storage_transactional_file_delete(PDO $db,array $config,string $path,callable $deleteRecord): void
{
    $quarantine='';
    if(is_file($path)){
        $dir=rtrim((string)$config['data_path'],'/\\').DIRECTORY_SEPARATOR.'temp'.DIRECTORY_SEPARATOR.'deleted';
        ensure_private_dir($dir);$quarantine=$dir.DIRECTORY_SEPARATOR.bin2hex(random_bytes(18)).'.pending';
        if(!@rename($path,$quarantine)) throw new RuntimeException('انتقال امن فایل برای حذف ممکن نشد.');
    }
    try{
        $db->beginTransaction();$deleteRecord();$db->commit();
        if($quarantine!==''&&is_file($quarantine))@unlink($quarantine);
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        if($quarantine!==''&&is_file($quarantine))@rename($quarantine,$path);
        throw $e;
    }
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

function storage_cleanup_deleted_temp(array $config): int
{
    $dir=rtrim((string)$config['data_path'],'/\\').DIRECTORY_SEPARATOR.'temp'.DIRECTORY_SEPARATOR.'deleted';
    if(!is_dir($dir))return 0;
    $cutoff=time()-86400;$removed=0;
    foreach(new DirectoryIterator($dir) as $item){
        if($item->isDot()||!$item->isFile()||str_ends_with($item->getFilename(),'.pending'))continue;
        if((int)$item->getMTime()<$cutoff&&@unlink($item->getPathname()))$removed++;
    }
    return $removed;
}

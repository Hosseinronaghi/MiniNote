<?php
require_once __DIR__.'/release_signatures.php';
/** MiniNote v1.6.0 — advanced workspace features: inbox, calendar, roles, plugins, updater. */

function advanced_initialize_schema(PDO $db): void
{
    $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS inbox_items (
 id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,title TEXT NOT NULL DEFAULT '',body TEXT NOT NULL DEFAULT '',source_url TEXT NOT NULL DEFAULT '',kind TEXT NOT NULL DEFAULT 'text',file_id INTEGER NULL,status TEXT NOT NULL DEFAULT 'new',created_at TEXT NOT NULL,updated_at TEXT NOT NULL,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(file_id) REFERENCES user_files(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_inbox_user_status ON inbox_items(user_id,status,created_at DESC);
CREATE TABLE IF NOT EXISTS roles (
 id INTEGER PRIMARY KEY AUTOINCREMENT,role_key TEXT NOT NULL UNIQUE,title TEXT NOT NULL,is_system INTEGER NOT NULL DEFAULT 0,created_at TEXT NOT NULL,updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS user_role_map (
 user_id INTEGER PRIMARY KEY,role_id INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS role_module_permissions (
 role_id INTEGER NOT NULL,module_key TEXT NOT NULL,can_view INTEGER NOT NULL DEFAULT 1,can_create INTEGER NOT NULL DEFAULT 1,can_edit INTEGER NOT NULL DEFAULT 1,can_delete INTEGER NOT NULL DEFAULT 1,can_publish INTEGER NOT NULL DEFAULT 0,PRIMARY KEY(role_id,module_key),FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS plugin_registry (
 plugin_key TEXT PRIMARY KEY,title TEXT NOT NULL,version TEXT NOT NULL DEFAULT '0.0.0',description TEXT NOT NULL DEFAULT '',enabled INTEGER NOT NULL DEFAULT 0,installed_at TEXT NOT NULL,updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS update_history (
 id INTEGER PRIMARY KEY AUTOINCREMENT,from_version TEXT NOT NULL,to_version TEXT NOT NULL,status TEXT NOT NULL,package_name TEXT NOT NULL DEFAULT '',message TEXT NOT NULL DEFAULT '',rollback_file TEXT NOT NULL DEFAULT '',created_at TEXT NOT NULL
);
SQL);
    sqlite_add_column($db,'entity_media_links',"transcript TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db,'public_shares',"password_hash TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db,'public_shares',"password_hint TEXT NOT NULL DEFAULT ''");

    $now=now();
    $db->prepare("INSERT OR IGNORE INTO roles(role_key,title,is_system,created_at,updated_at) VALUES('admin','مدیر',1,?,?),('member','کاربر',1,?,?)")->execute([$now,$now,$now,$now]);
    $roles=[];foreach($db->query('SELECT id,role_key FROM roles')?:[] as$r)$roles[$r['role_key']]=(int)$r['id'];
    foreach($db->query('SELECT id,role FROM users')?:[] as$u){$rid=($u['role']??'user')==='admin'?($roles['admin']??0):($roles['member']??0);if($rid)$db->prepare('INSERT OR IGNORE INTO user_role_map(user_id,role_id,created_at,updated_at) VALUES(?,?,?,?)')->execute([(int)$u['id'],$rid,$now,$now]);}
    $mods=array_keys(module_builtin_definitions());
    foreach($roles as$key=>$rid){foreach($mods as$m){$admin=$key==='admin';$db->prepare('INSERT OR IGNORE INTO role_module_permissions(role_id,module_key,can_view,can_create,can_edit,can_delete,can_publish) VALUES(?,?,?,?,?,?,?)')->execute([$rid,$m,1,1,1,$admin?1:0,$admin?1:0]);}}
}

function advanced_role_for_user(PDO $db,int $uid): ?array
{
    static $cache=[];$key=spl_object_id($db).':'.$uid;if(array_key_exists($key,$cache))return $cache[$key];
    $q=$db->prepare('SELECT r.* FROM roles r JOIN user_role_map ur ON ur.role_id=r.id WHERE ur.user_id=?');$q->execute([$uid]);return $cache[$key]=($q->fetch()?:null);
}
function advanced_module_can(PDO $db,int $uid,string $module,string $ability='view'): bool
{
    if(user_is_admin($db,$uid))return true;$role=advanced_role_for_user($db,$uid);if(!$role)return $ability==='view';
    static $cache=[];$key=spl_object_id($db).':'.$uid.':'.$module.':'.$ability;if(array_key_exists($key,$cache))return $cache[$key];
    $col=['view'=>'can_view','create'=>'can_create','edit'=>'can_edit','delete'=>'can_delete','publish'=>'can_publish'][$ability]??'can_view';
    $q=$db->prepare("SELECT $col FROM role_module_permissions WHERE role_id=? AND module_key=?");$q->execute([(int)$role['id'],$module]);$v=$q->fetchColumn();return $cache[$key]=($v===false?($ability==='view'):(bool)$v);
}

function render_inbox(PDO $db,int $uid): void
{
    $q=$db->prepare('SELECT i.*,uf.original_name,uf.mime_type FROM inbox_items i LEFT JOIN user_files uf ON uf.id=i.file_id WHERE i.user_id=? AND i.status<>\'archived\' ORDER BY (i.id=?) DESC,i.created_at DESC LIMIT 200');$q->execute([$uid,request_int('id')]);$rows=$q->fetchAll();
    echo '<div class="page-head"><div><p class="eyebrow">Quick Capture</p><h1>صندوق ورودی</h1><p class="muted">متن، لینک، ایده یا ویس را سریع ثبت کن و بعداً دسته‌بندی کن.</p></div></div>';
    echo '<section class="panel wide"><form method="post" class="inbox-quick-form">'.csrf_field().'<input type="hidden" name="action" value="save_inbox_item"><input name="title" placeholder="عنوان کوتاه"><textarea name="body" rows="2" placeholder="متن یا ایده…"></textarea><input type="url" name="source_url" placeholder="https://example.com"><button class="btn primary">＋ ثبت سریع</button></form></section>';
    echo '<div class="inbox-list">';if(!$rows)echo '<div class="empty">صندوق ورودی خالی است.</div>';
    foreach($rows as$r){echo '<article id="inbox-'.(int)$r['id'].'" class="panel inbox-card"><header><div><span class="badge">'.e($r['kind']).'</span><h3>'.e($r['title']?:'بدون عنوان').'</h3></div><small>'.e(fa_date($r['created_at'])).'</small></header>'.($r['body']?'<p>'.nl2br(e($r['body'])).'</p>':'').($r['source_url']?external_url_link_html((string)$r['source_url'],'↗ '.$r['source_url']):'').(!empty($r['file_id'])?'<audio controls preload="metadata" src="download.php?source=inbox&amp;inline=1&amp;id='.(int)$r['id'].'"></audio>':'').'<footer><form method="post">'.csrf_field().'<input type="hidden" name="action" value="inbox_to_note"><input type="hidden" name="id" value="'.(int)$r['id'].'"><button class="btn mini ghost">تبدیل به یادداشت</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="archive_inbox_item"><input type="hidden" name="id" value="'.(int)$r['id'].'"><button class="btn mini">آرشیو</button></form></footer></article>';}
    echo '</div>';
}

function render_calendar_view(PDO $db,int $uid): void
{
    $rows=[];
    if(module_user_can($db,$uid,'projects','view')){
        $q=$db->prepare("SELECT 'project' kind,id,title,COALESCE(due_date,'') at_date FROM projects WHERE user_id=? AND is_archived=0 AND due_date IS NOT NULL AND due_date<>''");$q->execute([$uid]);foreach($q as$r)$rows[]=$r;
        $q=$db->prepare("SELECT 'stage' kind,ps.id,ps.title,substr(ps.reminder_at,1,10) at_date,p.id project_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE p.user_id=? AND p.is_archived=0 AND ps.reminder_at IS NOT NULL AND ps.reminder_at<>''");$q->execute([$uid]);foreach($q as$r)$rows[]=$r;
    }
    if(module_user_can($db,$uid,'checklists','view')){$q=$db->prepare("SELECT 'checklist' kind,id,title,substr(reminder_at,1,10) at_date FROM checklists WHERE user_id=? AND is_archived=0 AND reminder_at IS NOT NULL AND reminder_at<>''");$q->execute([$uid]);foreach($q as$r)$rows[]=$r;}
    usort($rows,fn($a,$b)=>strcmp((string)$a['at_date'],(string)$b['at_date']));
    echo '<div class="page-head"><div><p class="eyebrow">Calendar</p><h1>تقویم کارها</h1><p class="muted">موعد پروژه‌ها و یادآوری مراحل و چک‌لیست‌ها در یک نما.</p></div></div><div class="calendar-agenda">';
    $last='';foreach($rows as$r){$d=(string)$r['at_date'];if($d!==$last){if($last!=='')echo '</section>';echo '<section class="panel agenda-day"><h2>'.e(jalali_date_only($d)).'</h2>';$last=$d;}$href=$r['kind']==='project'?url('project',['id'=>$r['id']]):($r['kind']==='checklist'?url('checklist',['id'=>$r['id']]):url('project',['id'=>$r['project_id']??0]));echo '<a class="agenda-item" href="'.$href.'"><span class="badge">'.e($r['kind']).'</span><b>'.e($r['title']).'</b></a>';}
    if($last!=='')echo '</section>';if(!$rows)echo '<div class="empty">موعد یا یادآوری ثبت‌شده‌ای وجود ندارد.</div>';echo '</div>';
}

function render_activity_center(PDO $db,int $uid): void
{
    $q=$db->prepare('SELECT a.*,p.title project_title FROM activity_log a LEFT JOIN projects p ON p.id=a.project_id WHERE a.user_id=? ORDER BY a.created_at DESC LIMIT 300');$q->execute([$uid]);
    $rows=array_values(array_filter($q->fetchAll(),static function(array $row)use($db,$uid):bool{
        $module=!empty($row['project_id'])?'projects':module_key_for_entity_type((string)($row['entity_type']??''));
        if($module===null){$prefix=strtok((string)($row['action']??''),'.');$module=module_key_for_entity_type($prefix===false?'':$prefix);}
        return $module===null||module_user_can($db,$uid,$module,'view');
    }));
    echo '<div class="page-head"><div><p class="eyebrow">Activity</p><h1>تاریخچه فعالیت</h1><p class="muted">تغییرهای مهم Workspace و پروژه‌ها.</p></div></div><section class="panel activity-timeline">';
    if(!$rows)echo '<div class="empty">هنوز فعالیتی ثبت نشده.</div>';foreach($rows as$r)echo '<div class="timeline-row"><i></i><div><b>'.e($r['summary']?:$r['action']).'</b><small>'.e($r['project_title']?:$r['entity_type']).' · '.e(fa_date($r['created_at'])).'</small></div></div>';echo '</section>';
}

function advanced_plugin_dir(): string {global $config;return rtrim((string)($config['plugin_path']??''),'/\\');}
function advanced_plugins(PDO $db): array {return $db->query('SELECT * FROM plugin_registry ORDER BY title,plugin_key')->fetchAll()?:[];}
function advanced_load_plugins(PDO $db): void
{
    global $config;
    $dir=advanced_plugin_dir();$pluginRoot=realpath($dir);if($pluginRoot===false||!is_dir($pluginRoot))return;
    foreach(advanced_plugins($db) as$p){
        if(!(int)$p['enabled'])continue;$key=(string)$p['plugin_key'];
        if(!preg_match('/^[a-z][a-z0-9_-]{1,63}$/',$key)){$db->prepare('UPDATE plugin_registry SET enabled=0,updated_at=? WHERE plugin_key=?')->execute([now(),$key]);continue;}
        $pluginDir=$pluginRoot.DIRECTORY_SEPARATOR.$key;$pluginReal=realpath($pluginDir);$file=$pluginDir.DIRECTORY_SEPARATOR.'bootstrap.php';$fileReal=realpath($file);
        if(is_link($pluginDir)||is_link($file)||$pluginReal===false||$fileReal===false||!storage_path_inside($pluginReal,$pluginRoot)||!storage_path_inside($fileReal,$pluginReal)||!is_file($fileReal)){$db->prepare('UPDATE plugin_registry SET enabled=0,updated_at=? WHERE plugin_key=?')->execute([now(),$key]);continue;}
        try{require_once $fileReal;}
        catch(Throwable $e){$db->prepare('UPDATE plugin_registry SET enabled=0,updated_at=? WHERE plugin_key=?')->execute([now(),$key]);mininote_log_event($config,'error','افزونه معیوب به‌صورت خودکار غیرفعال شد.',['plugin_key'=>$key,'exception'=>get_class($e),'detail'=>$e->getMessage()]);}
    }
}
function advanced_safe_zip_entries(ZipArchive $zip,int $maxFiles=4000,int $maxBytes=268435456,int $maxFileBytes=67108864): bool
{
    if($zip->numFiles<1||$zip->numFiles>$maxFiles)return false;$total=0;$seen=[];
    for($i=0;$i<$zip->numFiles;$i++){
        $n=str_replace('\\','/',(string)$zip->getNameIndex($i));
        if($n===''||str_starts_with($n,'/')||str_contains($n,"\0")||preg_match('/[\x00-\x1F\x7F]/',$n)||str_contains($n,'//'))return false;
        $canonical=rtrim($n,'/');$parts=explode('/',$canonical);foreach($parts as$part)if($part===''||$part==='.'||$part==='..'||str_contains($part,':')||preg_match('/[. ]\z/D',$part))return false;
        $canonical=strtolower($canonical);if(isset($seen[$canonical]))return false;$seen[$canonical]=true;
        $stat=$zip->statIndex($i);$size=(int)($stat['size']??0);$total+=$size;if($size>$maxFileBytes||$total>$maxBytes)return false;
        $opsys=0;$attr=0;if(method_exists($zip,'getExternalAttributesIndex')&&$zip->getExternalAttributesIndex($i,$opsys,$attr)){$mode=($attr>>16)&0170000;if($mode===0120000)return false;}
    }
    return true;
}
function advanced_remove_tree(string $path): void
{
    if(is_link($path)){@unlink($path);return;}if(!is_dir($path))return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as$item){if($item->isLink()||$item->isFile())@unlink($item->getPathname());else@rmdir($item->getPathname());}@rmdir($path);
}
function advanced_extract_zip(ZipArchive $zip,string $destination,string $prefix=''): void
{
    ensure_private_dir($destination);
    for($i=0;$i<$zip->numFiles;$i++){
        $name=str_replace('\\','/',(string)$zip->getNameIndex($i));if($prefix!==''&&!str_starts_with($name,$prefix))continue;$rel=$prefix!==''?substr($name,strlen($prefix)):$name;
        if($rel===''||str_ends_with($rel,'/'))continue;$out=$destination.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);ensure_private_dir(dirname($out));
        $in=$zip->getStream($name);if(!is_resource($in))throw new RuntimeException('خواندن '.$rel.' از ZIP ناموفق بود.');$fh=@fopen($out,'xb');if(!$fh){fclose($in);throw new RuntimeException('ساخت '.$rel.' ناموفق بود.');}
        $written=stream_copy_to_stream($in,$fh);fclose($in);fclose($fh);$stat=$zip->statIndex($i);$expected=(int)($stat['size']??0);if($written===false||$written!==$expected){@unlink($out);throw new RuntimeException('اعتبارسنجی '.$rel.' ناموفق بود.');}@chmod($out,0600);
    }
}
function advanced_install_plugin(PDO $db,string $tmp,string $original): array
{
    if(!class_exists('ZipArchive'))return [false,'ZipArchive فعال نیست.'];$z=new ZipArchive();if($z->open($tmp)!==true)return [false,'ZIP باز نشد.'];
    if(!advanced_safe_zip_entries($z,500,33554432)){$z->close();return [false,'ساختار یا حجم ZIP امن نیست.'];}
    $idx=$z->locateName('plugin.json',ZipArchive::FL_NOCASE);$boot=$z->locateName('bootstrap.php',ZipArchive::FL_NOCASE);
    if($idx===false||$boot===false){$z->close();return [false,'plugin.json و bootstrap.php باید در ریشه بسته باشند.'];}
    $manifestRaw=$z->getFromIndex($idx);$m=is_string($manifestRaw)?json_decode($manifestRaw,true):null;$key=strtolower(trim((string)($m['key']??'')));$version=trim((string)($m['version']??''));
    if(!is_array($m)||!preg_match('/^[a-z][a-z0-9_-]{1,63}$/',$key)||!preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/',$version)){$z->close();return [false,'کلید یا نسخه افزونه معتبر نیست.'];}
    $base=advanced_plugin_dir();ensure_private_dir($base);$dest=$base.DIRECTORY_SEPARATOR.$key;$stage=$base.DIRECTORY_SEPARATOR.'.install-'.$key.'-'.bin2hex(random_bytes(6));$previous=$base.DIRECTORY_SEPARATOR.'.previous-'.$key.'-'.bin2hex(random_bytes(6));
    try{
        advanced_extract_zip($z,$stage);$z->close();
        if(!is_file($stage.DIRECTORY_SEPARATOR.'plugin.json')||!is_file($stage.DIRECTORY_SEPARATOR.'bootstrap.php'))throw new RuntimeException('ساختار افزونه پس از استخراج معتبر نیست.');
        if(is_dir($dest)&&!@rename($dest,$previous))throw new RuntimeException('نسخه فعلی افزونه قابل جابه‌جایی نیست.');
        if(!@rename($stage,$dest)){if(is_dir($previous))@rename($previous,$dest);throw new RuntimeException('فعال‌سازی فایل‌های افزونه ناموفق بود.');}
        try{$db->prepare('INSERT INTO plugin_registry(plugin_key,title,version,description,enabled,installed_at,updated_at) VALUES(?,?,?,?,0,?,?) ON CONFLICT(plugin_key) DO UPDATE SET title=excluded.title,version=excluded.version,description=excluded.description,enabled=0,updated_at=excluded.updated_at')->execute([$key,text_substr((string)($m['title']??$key),0,120),$version,text_substr((string)($m['description']??''),0,1000),now(),now()]);}
        catch(Throwable $e){advanced_remove_tree($dest);if(is_dir($previous))@rename($previous,$dest);throw $e;}
        advanced_remove_tree($previous);return [true,'افزونه نصب شد و برای امنیت غیرفعال است؛ بعد از بررسی فعالش کن.'];
    }catch(Throwable $e){$z->close();advanced_remove_tree($stage);return [false,'نصب افزونه انجام نشد: '.$e->getMessage()];}
}

function advanced_current_version(): string {return trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'))?:'0.0.0';}
function advanced_update_manifest(ZipArchive $z): ?array
{
    foreach(['update-manifest.json','mininote-app/update-manifest.json'] as$n){$i=$z->locateName($n,ZipArchive::FL_NOCASE);if($i!==false){$stat=$z->statIndex($i);if((int)($stat['size']??0)>262144)return null;$raw=$z->getFromIndex($i);$m=is_string($raw)?json_decode($raw,true):null;if(is_array($m))return $m;}}return null;
}
function advanced_make_code_rollback(array $config,string $version): ?string
{
    if(!class_exists('ZipArchive'))return null;$dir=(string)$config['backup_path'];ensure_private_dir($dir);$name='mininote-code-rollback-'.$version.'-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.zip';$path=$dir.DIRECTORY_SEPARATOR.$name;$pending=$path.'.pending';$z=new ZipArchive();if($z->open($pending,ZipArchive::CREATE|ZipArchive::EXCL)!==true)return null;$root=dirname(__DIR__);
    try{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));$count=0;foreach($it as$f){if(!$f->isFile()||$f->isLink())continue;$p=$f->getPathname();$rel=str_replace('\\','/',substr($p,strlen($root)+1));if(preg_match('#^(?:mininote-data|storage|files-storage|plugins|\.git)(?:/|$)#',$rel)||$rel==='config.php'||str_starts_with($rel,'.env'))continue;if(!$z->addFile($p,$rel))throw new RuntimeException('افزودن فایل به Snapshot ناموفق بود.');$count++;}if($count<1||!$z->close())throw new RuntimeException('Snapshot خالی یا ناقص است.');$check=new ZipArchive();if($check->open($pending,ZipArchive::CHECKCONS)!==true){@unlink($pending);throw new RuntimeException('Snapshot معتبر نیست.');}$valid=$check->numFiles>0;$check->close();if(!$valid||!@rename($pending,$path))throw new RuntimeException('نهایی‌سازی Snapshot ناموفق بود.');@chmod($path,0600);return $name;}catch(Throwable $e){try{$z->close();}catch(Throwable $ignored){}@unlink($pending);return null;}
}
function advanced_rollback_sidecar_path(array $config,string $name): string
{
    return rtrim((string)$config['backup_path'],'/\\').DIRECTORY_SEPARATOR.$name.'.created.json';
}
function advanced_store_rollback_created(array $config,string $name,array $paths): bool
{
    $paths=array_values(array_unique(array_filter(array_map(static fn($v)=>str_replace('\\','/',trim((string)$v)),$paths),static fn($v)=>$v!=='')));
    $json=json_encode(['version'=>1,'created'=>$paths],JSON_UNESCAPED_SLASHES);if(!is_string($json))return false;
    $path=advanced_rollback_sidecar_path($config,$name);$tmp=$path.'.pending-'.bin2hex(random_bytes(4));
    if(@file_put_contents($tmp,$json,LOCK_EX)===false){@unlink($tmp);return false;}@chmod($tmp,0600);if(!@rename($tmp,$path)){@unlink($tmp);return false;}return true;
}
function advanced_rollback_created(array $config,string $name): array
{
    $path=advanced_rollback_sidecar_path($config,$name);if(!is_file($path))return [];
    if((int)@filesize($path)>524288)throw new RuntimeException('فهرست فایل‌های جدید Rollback بیش از حد بزرگ است.');
    $raw=@file_get_contents($path);$data=is_string($raw)?json_decode($raw,true):null;if(!is_array($data)||($data['version']??null)!==1||!is_array($data['created']??null)||count($data['created'])>4000)throw new RuntimeException('فهرست فایل‌های جدید Rollback معتبر نیست.');
    return array_values(array_map('strval',$data['created']));
}
function advanced_path_protected(string $rel): bool
{
    if($rel==='config.php'||str_starts_with($rel,'.env'))return true;
    foreach(['mininote-data','storage','files-storage','plugins','.git']as$root)if($rel===$root||str_starts_with($rel,$root.'/'))return true;
    return false;
}
function advanced_safe_target_path(string $root,string $rel): ?string
{
    $base=realpath($root);$rel=str_replace('\\','/',$rel);
    if($base===false||$rel===''||str_starts_with($rel,'/')||str_contains($rel,"\0")||str_contains($rel,'//'))return null;
    $parts=explode('/',$rel);$cursor=$base;
    foreach($parts as$part){if($part===''||$part==='.'||$part==='..'||str_contains($part,':')||preg_match('/[. ]\z/D',$part))return null;$cursor.=DIRECTORY_SEPARATOR.$part;if(is_link($cursor))return null;if(file_exists($cursor)){$real=realpath($cursor);if($real===false||!storage_path_inside($real,$base))return null;}}
    return $cursor;
}
function advanced_verify_package_files(ZipArchive $z,array $manifest,string $prefix): void
{
    $files=$manifest['files']??null;if(!is_array($files)||!$files)throw new InvalidArgumentException('بسته باید فهرست کامل هش فایل‌ها را داشته باشد.');
    $found=[];$seen=[];
    for($i=0;$i<$z->numFiles;$i++){
        $entry=(string)$z->getNameIndex($i);if(isset($seen[$entry]))throw new InvalidArgumentException('مسیر تکراری در بسته.');$seen[$entry]=true;
        if($prefix!==''&&!str_starts_with($entry,$prefix))throw new InvalidArgumentException('فایل بیرون از ریشهٔ بسته.');
        $rel=$prefix!==''?substr($entry,strlen($prefix)):$entry;
        if($rel===''||str_ends_with($rel,'/')||$rel==='update-manifest.json'||advanced_path_protected($rel))continue;
        $expected=$files[$rel]??null;if(!is_string($expected)||!preg_match('/\A[a-f0-9]{64}\z/',$expected))throw new InvalidArgumentException('هش فایل نصب‌شونده ثبت نشده است: '.$rel);
        $in=$z->getStream($entry);if(!$in)throw new InvalidArgumentException('خواندن فایل بسته ناموفق بود.');$hash=hash_init('sha256');hash_update_stream($hash,$in);fclose($in);
        if(!hash_equals($expected,hash_final($hash)))throw new InvalidArgumentException('هش فایل بسته مطابقت ندارد: '.$rel);$found[$rel]=true;
    }
    foreach($files as $rel=>$hash)if(!advanced_path_protected((string)$rel)&&$rel!=='update-manifest.json'&&!isset($found[$rel]))throw new InvalidArgumentException('فایل فهرست‌شده در بسته نیست.');
}
function advanced_install_update(PDO $db,array $config,string $tmp,string $original): array
{
    $previous=null;
    try{$previous=mininote_runtime_exclusive($config);return advanced_install_update_locked($db,$config,$tmp,$original);}
    catch(Throwable $e){mininote_log_event($config,'error','Update stopped',['detail'=>$e->getMessage()]);return [false,'بروزرسانی انجام نشد؛ فایل بسته یا دسترسی انحصاری معتبر نیست.'];}
    finally{if($previous!==null)mininote_runtime_release($previous);}
}
function advanced_install_update_locked(PDO $db,array $config,string $tmp,string $original): array
{
    if(!class_exists('ZipArchive'))return [false,'ZipArchive روی هاست فعال نیست.'];$z=new ZipArchive();if($z->open($tmp)!==true)return [false,'فایل ZIP باز نشد.'];
    if(!advanced_safe_zip_entries($z,4000,268435456)){$z->close();return [false,'ZIP شامل مسیر، Symlink یا حجم ناامن است.'];}
    // v1.6.7 — optional pinned package hash. When the administrator sets
    // update_expected_sha256 in config, the whole ZIP must match before
    // anything else from the package is trusted.
    $expectedZipHash=strtolower(trim((string)($config['update_expected_sha256']??'')));
    if($expectedZipHash!==''){
        if(!preg_match('/\A[0-9a-f]{64}\z/',$expectedZipHash)){$z->close();return [false,'مقدار update_expected_sha256 در تنظیمات معتبر نیست.'];}
        $zipHash=(string)hash_file('sha256',$tmp);
        if($zipHash===''||!hash_equals($expectedZipHash,$zipHash)){$z->close();return [false,'هش فایل ZIP با مقدار مورد انتظار مطابقت ندارد.'];}
    }
    $m=advanced_update_manifest($z);if(!$m||($m['app']??'')!=='MiniNote'||!in_array((string)($m['package_type']??'update'),['update','release'],true)){$z->close();return [false,'این بسته بروزرسانی معتبر MiniNote نیست.'];}
    $to=trim((string)($m['version']??''));$from=advanced_current_version();$min=trim((string)($m['min_version']??''));$versionPattern='/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/';
    if(!preg_match($versionPattern,$to)||($min!==''&&!preg_match($versionPattern,$min))){$z->close();return [false,'شماره نسخه بسته معتبر نیست.'];}
    if($min!==''&&version_compare($from,$min,'<')){$z->close();return [false,'برای نصب این بسته ابتدا MiniNote را حداقل به نسخه '.$min.' ارتقا بده.'];}
    if(version_compare($to,$from,'<=')){$z->close();return [false,'نسخه بسته باید جدیدتر از نسخه فعلی باشد.'];}
    $manifestSchema=$m['schema_version']??null;$currentSchema=(int)advanced_meta_get($db,'schema_version','0');
    if(!is_int($manifestSchema)||$manifestSchema<1||$manifestSchema<$currentSchema){$z->close();return [false,'نسخه Schema در Manifest معتبر یا سازگار نیست.'];}
    $prefix=$z->locateName('mininote-app/update-manifest.json')!==false?'mininote-app/':'';
    $versionIndex=$z->locateName($prefix.'VERSION',ZipArchive::FL_NOCASE);$versionStat=$versionIndex===false?false:$z->statIndex($versionIndex);$packageVersion=($versionIndex===false||(int)($versionStat['size']??0)>128)?false:$z->getFromIndex($versionIndex);
    if(!is_string($packageVersion)||trim($packageVersion)!==$to){$z->close();return [false,'فایل VERSION بسته با Manifest هم‌خوان نیست.'];}
    try{release_verify_signature($z,$config,$prefix);advanced_verify_package_files($z,$m,$prefix);}catch(Throwable $e){$z->close();return [false,$e->getMessage()];}
    $lock=(string)$config['data_path'].DIRECTORY_SEPARATOR.'upgrade.lock';if(is_file($lock)&&time()-filemtime($lock)>=1800)@unlink($lock);$lockHandle=@fopen($lock,'x');
    if(!$lockHandle){$z->close();return [false,'یک بروزرسانی دیگر در حال اجراست.'];}fwrite($lockHandle,(string)getmypid());fclose($lockHandle);
    try{[$bok,$bname]=professional_create_backup($db,$config);if(!$bok)throw new RuntimeException('Backup داده قبل از بروزرسانی ساخته نشد: '.$bname);$rollback=advanced_make_code_rollback($config,$from);if(!$rollback)throw new RuntimeException('Snapshot کد برای Rollback ساخته نشد.');}
    catch(Throwable $e){$z->close();@unlink($lock);return [false,$e->getMessage()];}
    $root=dirname(__DIR__);$deleteList=is_array($m['delete']??null)?$m['delete']:[];$created=[];$createdRel=[];
    try{
        if(function_exists('mininote_upgrade_record')){
            $futureNew=[];
            foreach(array_keys($m['files']) as $relative)if(!advanced_path_protected($relative)){
                $target=advanced_safe_target_path($root,$relative);
                if($target===null)throw new RuntimeException('مسیر بسته معتبر نیست.');
                if(!file_exists($target))$futureNew[]=$relative;
            }
            if(!advanced_store_rollback_created($config,$rollback,$futureNew))throw new RuntimeException('ثبت فایل‌های جدید ناموفق بود.');
            mininote_upgrade_record($config,['phase'=>'copy','rollback'=>$rollback,'from_schema'=>$currentSchema,'schema'=>$manifestSchema,'version'=>$to]);
        }

        foreach($deleteList as$rel){$rel=str_replace('\\','/',(string)$rel);if($rel===''||advanced_path_protected($rel))continue;$path=advanced_safe_target_path($root,$rel);if($path===null)throw new RuntimeException('مسیر حذف در Manifest نامعتبر است.');if(is_file($path)&&!@unlink($path))throw new RuntimeException('حذف فایل قدیمی '.$rel.' ناموفق بود.');}
        for($i=0;$i<$z->numFiles;$i++){
            $name=str_replace('\\','/',(string)$z->getNameIndex($i));if($prefix!==''&&!str_starts_with($name,$prefix))continue;$rel=$prefix!==''?substr($name,strlen($prefix)):$name;
            if($rel===''||str_ends_with($rel,'/')||advanced_path_protected($rel))continue;
            $out=advanced_safe_target_path($root,$rel);if($out===null)throw new RuntimeException('مسیر مقصد '.$rel.' نامعتبر است.');$par=dirname($out);if(!is_dir($par)&&!@mkdir($par,0755,true)&&!is_dir($par))throw new RuntimeException('ساخت پوشه '.$rel.' ناموفق بود.');
            $existed=is_file($out);$temp=$out.'.update-'.bin2hex(random_bytes(5));$in=$z->getStream($name);if(!is_resource($in))throw new RuntimeException('خواندن '.$rel.' ناموفق بود.');$fh=@fopen($temp,'xb');if(!$fh){fclose($in);throw new RuntimeException('نوشتن '.$rel.' ناموفق بود.');}$written=stream_copy_to_stream($in,$fh);fclose($in);fclose($fh);$stat=$z->statIndex($i);$expected=(int)($stat['size']??0);if($written===false||$written!==$expected){@unlink($temp);throw new RuntimeException('اعتبارسنجی '.$rel.' ناموفق بود.');}@chmod($temp,0644);if(!@rename($temp,$out)){@unlink($temp);throw new RuntimeException('جایگزینی '.$rel.' ناموفق بود.');}if(!$existed){$created[]=$out;$createdRel[]=$rel;}
        }
        if(!$z->close())throw new RuntimeException('نهایی‌سازی خواندن بسته بروزرسانی ناموفق بود.');
        if(!advanced_store_rollback_created($config,$rollback,$createdRel))throw new RuntimeException('ثبت فهرست فایل‌های جدید برای Rollback ناموفق بود.');
        if(function_exists('mininote_upgrade_record'))mininote_upgrade_record($config,['phase'=>'health','rollback'=>$rollback,'from_schema'=>$currentSchema,'schema'=>$manifestSchema,'version'=>$to]);
        try{$db->prepare('INSERT INTO update_history(from_version,to_version,status,package_name,message,rollback_file,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$from,$to,'installed',$original,'بسته نصب شد؛ Migration در درخواست بعدی اجرا می‌شود.',$rollback,now()]);}catch(Throwable $historyError){mininote_log_event($config,'warning','ثبت تاریخچه بروزرسانی ناموفق بود.',['detail'=>$historyError->getMessage()]);}
        @unlink($lock);return [true,'نسخه '.$to.' نصب شد. صفحه را Refresh کن تا Migration جدید اجرا شود.'];
    }catch(Throwable $e){try{$z->close();}catch(Throwable $ignored){}foreach(array_reverse($created)as$createdPath)if(is_file($createdPath))@unlink($createdPath);[$rbOk,$rbMsg]=advanced_restore_code_rollback($config,$rollback);if($rbOk&&function_exists('mininote_upgrade_state_path'))@unlink(mininote_upgrade_state_path($config));$message=$e->getMessage().($rbOk?' | rollback خودکار انجام شد.':' | rollback خودکار ناموفق: '.$rbMsg);try{$db->prepare('INSERT INTO update_history(from_version,to_version,status,package_name,message,rollback_file,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$from,$to,$rbOk?'rolled_back':'failed',$original,$message,$rollback,now()]);}catch(Throwable $historyError){mininote_log_event($config,'warning','ثبت شکست بروزرسانی ناموفق بود.',['detail'=>$historyError->getMessage()]);}@unlink($lock);return [false,'بروزرسانی متوقف شد: '.$e->getMessage().($rbOk?' — کد به‌صورت خودکار Rollback شد.':' — Snapshot Rollback حفظ شد.')];}
}

function render_plugins_page(PDO $db,int $uid): void
{
    if(!user_is_admin($db,$uid)){echo '<div class="empty">دسترسی مدیر لازم است.</div>';return;}$rows=advanced_plugins($db);echo '<div class="page-head"><div><p class="eyebrow">Plugins</p><h1>افزونه‌ها</h1><p class="muted">فقط بسته‌های مورد اعتماد را نصب کن؛ افزونه فعال می‌تواند PHP اجرا کند.</p></div></div><section class="panel"><form method="post" enctype="multipart/form-data" class="stack">'.csrf_field().'<input type="hidden" name="action" value="install_plugin"><label>فایل ZIP افزونه<input type="file" name="plugin_zip" accept=".zip" required></label><button class="btn primary">نصب افزونه</button></form></section><div class="plugin-list">';if(!$rows)echo '<div class="empty">افزونه‌ای نصب نشده.</div>';foreach($rows as$p)echo '<article class="panel"><div class="section-head"><div><h3>'.e($p['title']).'</h3><p class="muted">'.e($p['plugin_key']).' · '.e($p['version']).'</p></div><div class="head-actions"><form method="post">'.csrf_field().'<input type="hidden" name="action" value="toggle_plugin"><input type="hidden" name="plugin_key" value="'.e($p['plugin_key']).'"><button class="btn '.((int)$p['enabled']?'danger':'primary').'">'.((int)$p['enabled']?'غیرفعال':'فعال').' کردن</button></form><form method="post" data-confirm="افزونه و فایل‌هایش حذف شود؟">'.csrf_field().'<input type="hidden" name="action" value="delete_plugin"><input type="hidden" name="plugin_key" value="'.e($p['plugin_key']).'"><button class="btn danger">حذف</button></form></div></div><p>'.e($p['description']).'</p></article>';echo '</div>';
}

function advanced_action_ability(string $action,?array $input=null): string
{
    $input??=$_POST??[];
    if(str_contains($action,'delete')||str_contains($action,'purge'))return 'delete';
    if(str_contains($action,'public')||str_contains($action,'share_'))return 'publish';
    if(in_array($action,['apply_template_to_project_stage','apply_checklist_to_project_stage','detach_project_template_item','reconnect_project_template_item','detach_project_checklist_item','reconnect_project_checklist_item'],true))return 'view';
    if(in_array($action,['save_inbox_item','inbox_to_note','upload_library_file','import_bookmarks'],true))return 'create';
    if(in_array($action,['save_note','save_checklist','save_project','save_link','save_template'],true))return (int)($input['id']??0)>0?'edit':'create';
    if(str_starts_with($action,'add_')||str_starts_with($action,'create_')||str_starts_with($action,'save_')&&str_contains($action,'new'))return 'create';
    return 'edit';
}

function advanced_code_rollback_files(array $config): array
{
    $dir=(string)$config['backup_path'];$rows=[];foreach(glob($dir.DIRECTORY_SEPARATOR.'mininote-code-rollback-*.zip')?:[] as$p)if(is_file($p))$rows[]=['name'=>basename($p),'mtime'=>(int)filemtime($p),'size'=>(int)filesize($p)];usort($rows,fn($a,$b)=>$b['mtime']<=>$a['mtime']);return $rows;
}
function advanced_restore_code_rollback(array $config,string $name): array
{
    $previous=null;
    try{$previous=mininote_runtime_exclusive($config);return advanced_restore_code_rollback_locked($config,$name);}
    catch(Throwable $e){return [false,'Rollback کد انجام نشد؛ دسترسی انحصاری در دسترس نیست.'];}
    finally{if($previous!==null)mininote_runtime_release($previous);}
}
function advanced_restore_code_rollback_locked(array $config,string $name): array
{
    if(!preg_match('/^mininote-code-rollback-[A-Za-z0-9._-]+-[0-9]{8}-[0-9]{6}(?:-[a-f0-9]{8})?\.zip$/',$name))return [false,'نام Snapshot معتبر نیست.'];
    $path=rtrim((string)$config['backup_path'],'/\\').DIRECTORY_SEPARATOR.$name;if(!is_file($path)||!class_exists('ZipArchive'))return [false,'Snapshot یا ZipArchive در دسترس نیست.'];$z=new ZipArchive();if($z->open($path)!==true)return [false,'Snapshot باز نشد.'];
    if(!advanced_safe_zip_entries($z,4000,268435456)){$z->close();return [false,'ساختار Snapshot ناامن است.'];}
    $root=dirname(__DIR__);$work=rtrim((string)$config['backup_path'],'/\\').DIRECTORY_SEPARATOR.'.rollback-work-'.bin2hex(random_bytes(6));$stage=$work.DIRECTORY_SEPARATOR.'stage';$recovery=$work.DIRECTORY_SEPARATOR.'recovery';$replaced=[];
    try{
        $entries=[];$snapshotPaths=[];
        for($i=0;$i<$z->numFiles;$i++){$rel=str_replace('\\','/',(string)$z->getNameIndex($i));if($rel===''||str_ends_with($rel,'/')||advanced_path_protected($rel))continue;$out=advanced_safe_target_path($root,$rel);if($out===null)throw new RuntimeException('مسیر Snapshot نامعتبر است.');$entries[]=['rel'=>$rel,'out'=>$out];$snapshotPaths[strtolower($rel)]=true;}
        $cleanup=[];foreach(advanced_rollback_created($config,$name)as$rel){$rel=str_replace('\\','/',$rel);if($rel===''||isset($snapshotPaths[strtolower($rel)])||advanced_path_protected($rel))continue;$out=advanced_safe_target_path($root,$rel);if($out===null)throw new RuntimeException('مسیر فایل جدید Rollback نامعتبر است.');$cleanup[]=['rel'=>$rel,'out'=>$out];}
        advanced_extract_zip($z,$stage);if(!$z->close())throw new RuntimeException('خواندن Snapshot کامل نشد.');
        foreach($entries as$entry){$rel=$entry['rel'];$out=$entry['out'];$source=$stage.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);if(!is_file($source)||is_link($source))throw new RuntimeException('فایل استخراج‌شده Snapshot معتبر نیست.');$par=dirname($out);if(!is_dir($par)&&!@mkdir($par,0755,true)&&!is_dir($par))throw new RuntimeException('ساخت پوشه مقصد ناموفق بود.');$old=null;if(is_file($out)){$old=$recovery.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);ensure_private_dir(dirname($old));if(!@rename($out,$old))throw new RuntimeException('نگهداری نسخه فعلی '.$rel.' ناموفق بود.');}$replaced[]=['out'=>$out,'old'=>$old];if(!@rename($source,$out))throw new RuntimeException('جایگزینی '.$rel.' ناموفق بود.');@chmod($out,0644);}
        foreach($cleanup as$entry){$out=$entry['out'];if(!file_exists($out))continue;if(!is_file($out)||is_link($out))throw new RuntimeException('فایل جدید Rollback قابل پاک‌سازی نیست.');$old=$recovery.DIRECTORY_SEPARATOR.'created'.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$entry['rel']);ensure_private_dir(dirname($old));if(!@rename($out,$old))throw new RuntimeException('پاک‌سازی فایل جدید '.$entry['rel'].' ناموفق بود.');$replaced[]=['out'=>$out,'old'=>$old];}
        advanced_remove_tree($work);@unlink(advanced_rollback_sidecar_path($config,$name));return [true,'Snapshot کد به‌صورت اتمیک بازگردانی و فایل‌های جدید بروزرسانی پاک‌سازی شدند.'];
    }catch(Throwable $e){
        try{$z->close();}catch(Throwable $ignored){}
        foreach(array_reverse($replaced)as$entry){if(is_file($entry['out'])||is_link($entry['out']))@unlink($entry['out']);if(is_string($entry['old'])&&is_file($entry['old'])){if(!is_dir(dirname($entry['out'])))@mkdir(dirname($entry['out']),0755,true);@rename($entry['old'],$entry['out']);}}
        advanced_remove_tree($work);return [false,'بازگردانی Snapshot ناموفق بود و فایل‌های فعلی حفظ شدند: '.$e->getMessage()];
    }
}
function advanced_meta_get(PDO $db,string $key,string $default=''): string {$q=$db->prepare('SELECT meta_value FROM app_meta WHERE meta_key=?');$q->execute([$key]);$v=$q->fetchColumn();return $v===false?$default:(string)$v;}
function advanced_meta_set(PDO $db,string $key,string $value): void {$db->prepare('INSERT INTO app_meta(meta_key,meta_value) VALUES(?,?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value')->execute([$key,$value]);}
function advanced_github_latest(string $repo): array
{
    if(!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#',$repo))return [false,'نام Repository باید به شکل owner/repo باشد.',null];if(!function_exists('curl_init'))return [false,'cURL روی هاست فعال نیست.',null];$ch=curl_init('https://api.github.com/repos/'.$repo.'/releases/latest');curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_MAXFILESIZE=>2097152,CURLOPT_USERAGENT=>'MiniNote-Updater/1.6.2',CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json']]);$body=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);if($code!==200||!is_string($body)||strlen($body)>2097152)return [false,'دریافت Release از GitHub ناموفق بود.',null];$j=json_decode($body,true);if(!is_array($j))return [false,'پاسخ GitHub معتبر نیست.',null];$asset=null;foreach($j['assets']??[] as$a){$n=(string)($a['name']??'');if(preg_match('/^mininote-php-workspace-v[0-9].*\.zip$/i',$n)&&!str_contains(strtolower($n),'github-source')){$asset=$a;break;}}return [true,'Release پیدا شد.',['tag'=>$j['tag_name']??'','name'=>$j['name']??'','body'=>$j['body']??'','asset_name'=>$asset['name']??'','asset_url'=>$asset['browser_download_url']??'']];
}
function advanced_download_github_asset(string $url,string $dest): array
{
    $allowed=['github.com','objects.githubusercontent.com','release-assets.githubusercontent.com'];$parts=parse_url($url);if(($parts['scheme']??'')!=='https'||!in_array(strtolower((string)($parts['host']??'')),$allowed,true))return [false,'آدرس دانلود GitHub معتبر نیست.'];
    $fh=fopen($dest,'wb');if(!$fh)return [false,'فایل موقت ساخته نشد.'];$ch=curl_init($url);$max=268435456;
    curl_setopt_array($ch,[CURLOPT_FILE=>$fh,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5,CURLOPT_TIMEOUT=>120,CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_USERAGENT=>'MiniNote-Updater/1.6.2',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NOPROGRESS=>false,CURLOPT_XFERINFOFUNCTION=>static function($resource,$downloadTotal,$downloaded)use($max){return ($downloadTotal>$max||$downloaded>$max)?1:0;}]);
    $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$effective=(string)curl_getinfo($ch,CURLINFO_EFFECTIVE_URL);curl_close($ch);fclose($fh);$effectiveHost=strtolower((string)(parse_url($effective,PHP_URL_HOST)?:''));
    if(!$ok||$code<200||$code>=300||!in_array($effectiveHost,$allowed,true)||!is_file($dest)||(int)filesize($dest)<1||(int)filesize($dest)>$max){@unlink($dest);return [false,'دانلود Release ناموفق یا خارج از محدوده مجاز بود.'];}return [true,$dest];
}

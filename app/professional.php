<?php
require_once __DIR__."/advanced.php";

function professional_initialize_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS entity_versions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        entity_type TEXT NOT NULL,
        entity_id INTEGER NOT NULL,
        title TEXT NOT NULL DEFAULT '',
        snapshot_json TEXT NOT NULL,
        created_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_entity_versions_entity ON entity_versions(user_id,entity_type,entity_id,id DESC)');

    $db->exec("CREATE TABLE IF NOT EXISTS activity_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        project_id INTEGER NULL,
        entity_type TEXT NOT NULL DEFAULT '',
        entity_id INTEGER NOT NULL DEFAULT 0,
        action TEXT NOT NULL,
        summary TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_activity_log_project ON activity_log(user_id,project_id,id DESC)');

    $db->exec("CREATE TABLE IF NOT EXISTS project_stage_dependencies (
        stage_id INTEGER NOT NULL,
        depends_on_stage_id INTEGER NOT NULL,
        created_at TEXT NOT NULL,
        PRIMARY KEY(stage_id,depends_on_stage_id),
        FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
        FOREIGN KEY(depends_on_stage_id) REFERENCES project_stages(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_stage_dependencies_dep ON project_stage_dependencies(depends_on_stage_id,stage_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS trash_bin (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        entity_type TEXT NOT NULL,
        entity_id INTEGER NOT NULL,
        title TEXT NOT NULL DEFAULT '',
        payload_json TEXT NOT NULL,
        deleted_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_trash_bin_user ON trash_bin(user_id,id DESC)');
}

function professional_entity_config(string $type): ?array
{
    return [
        'note' => ['notes','title'],
        'project' => ['projects','title'],
        'checklist' => ['checklists','title'],
        'template' => ['workflow_templates','title'],
        'link' => ['links','title'],
    ][$type] ?? null;
}

function professional_snapshot_entity(PDO $db,int $uid,string $type,int $id): void
{
    $cfg=professional_entity_config($type); if(!$cfg||$id<1)return;
    [$table,$titleCol]=$cfg;
    $q=$db->prepare("SELECT * FROM $table WHERE id=? AND user_id=? LIMIT 1");$q->execute([$id,$uid]);$row=$q->fetch();if(!$row)return;
    $snapshot=['entity'=>$row];
    if($type==='project'){
        $s=$db->prepare('SELECT * FROM project_stages WHERE project_id=? ORDER BY position,id');$s->execute([$id]);$snapshot['stages']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_supplemental_notes WHERE project_id=? ORDER BY position,id');$s->execute([$id]);$snapshot['supplements']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_files WHERE project_id=? ORDER BY id');$s->execute([$id]);$snapshot['project_files']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_note_links WHERE project_id=? ORDER BY stage_id,position');$s->execute([$id]);$snapshot['stage_note_links']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_template_links WHERE project_id=?');$s->execute([$id]);$snapshot['stage_template_links']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_template_items WHERE project_id=? ORDER BY id');$s->execute([$id]);$snapshot['stage_template_items']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_checklist_links WHERE project_id=?');$s->execute([$id]);$snapshot['stage_checklist_links']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_checklist_items WHERE project_id=? ORDER BY id');$s->execute([$id]);$snapshot['stage_checklist_items']=$s->fetchAll();
        $s=$db->prepare('SELECT d.* FROM project_stage_dependencies d JOIN project_stages ps ON ps.id=d.stage_id WHERE ps.project_id=? ORDER BY d.stage_id,d.depends_on_stage_id');$s->execute([$id]);$snapshot['stage_dependencies']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_comments WHERE project_id=? ORDER BY id');$s->execute([$id]);$snapshot['stage_comments']=$s->fetchAll();
    } elseif($type==='note'){
        $s=$db->prepare('SELECT * FROM note_media WHERE note_id=? ORDER BY id');$s->execute([$id]);$snapshot['note_media']=$s->fetchAll();
        if(function_exists('work_note_media')){$s=$db->prepare('SELECT * FROM work_notes WHERE note_id=?');$s->execute([$id]);$snapshot['work_notes']=$s->fetchAll();}
        $s=$db->prepare('SELECT * FROM project_stage_note_links WHERE note_id=? ORDER BY stage_id,position');$s->execute([$id]);$snapshot['stage_note_links']=$s->fetchAll();
    } elseif($type==='checklist'){
        $s=$db->prepare('SELECT * FROM checklist_items WHERE checklist_id=? ORDER BY position,id');$s->execute([$id]);$snapshot['items']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_checklist_links WHERE checklist_id=?');$s->execute([$id]);$snapshot['stage_checklist_links']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_checklist_items WHERE checklist_id=? ORDER BY id');$s->execute([$id]);$snapshot['stage_checklist_items']=$s->fetchAll();
    } elseif($type==='template'){
        $s=$db->prepare('SELECT * FROM workflow_template_stages WHERE template_id=? ORDER BY position,id');$s->execute([$id]);$snapshot['items']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_template_links WHERE template_id=?');$s->execute([$id]);$snapshot['stage_template_links']=$s->fetchAll();
        $s=$db->prepare('SELECT * FROM project_stage_template_items WHERE template_id=? ORDER BY id');$s->execute([$id]);$snapshot['stage_template_items']=$s->fetchAll();
    }
    if(function_exists('favorite_get')&&in_array($type,['project','checklist','link'],true)){
        $sql=match($type){'project'=>'SELECT t.* FROM favorite_tasks t JOIN project_stages s ON s.id=t.project_stage_id WHERE s.project_id=?','checklist'=>'SELECT t.* FROM favorite_tasks t JOIN checklist_items i ON i.id=t.checklist_item_id WHERE i.checklist_id=?','link'=>'SELECT * FROM favorite_tasks WHERE link_id=?'};
        $taskQuery=$db->prepare($sql);$taskQuery->execute([$id]);$snapshot['favorite_tasks']=$taskQuery->fetchAll();
    }
    $json=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false)return;
    $last=$db->prepare('SELECT snapshot_json FROM entity_versions WHERE user_id=? AND entity_type=? AND entity_id=? ORDER BY id DESC LIMIT 1');$last->execute([$uid,$type,$id]);
    if((string)$last->fetchColumn()===$json)return;
    $db->prepare('INSERT INTO entity_versions(user_id,entity_type,entity_id,title,snapshot_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$type,$id,(string)($row[$titleCol]??''),$json,now()]);
    // v1.6.7 — cap version history: keep only the newest 50 snapshots per entity.
    $db->prepare('DELETE FROM entity_versions WHERE user_id=? AND entity_type=? AND entity_id=? AND id NOT IN (SELECT id FROM entity_versions WHERE user_id=? AND entity_type=? AND entity_id=? ORDER BY id DESC LIMIT 50)')->execute([$uid,$type,$id,$uid,$type,$id]);
}

// v1.6.7 — periodic housekeeping for tables with no natural size bound.
function professional_prune_old_data(PDO $db,array $config): array
{
    $pruned=['activity_log'=>0,'security_attempts'=>0];
    try{
        $del=$db->prepare('DELETE FROM activity_log WHERE created_at<?');$del->execute([date('Y-m-d H:i:s',time()-90*86400)]);$pruned['activity_log']=(int)$del->rowCount();
    }catch(Throwable $e){mininote_log_event($config,'warning','Prune activity_log failed.',['detail'=>$e->getMessage()]);}
    try{
        $del=$db->prepare('DELETE FROM security_attempts WHERE created_at<?');$del->execute([date('Y-m-d H:i:s',time()-7*86400)]);$pruned['security_attempts']=(int)$del->rowCount();
    }catch(Throwable $e){mininote_log_event($config,'warning','Prune security_attempts failed.',['detail'=>$e->getMessage()]);}
    return $pruned;
}

function professional_log(PDO $db,int $uid,string $action,string $summary='',?int $projectId=null,string $entityType='',int $entityId=0): void
{
    $db->prepare('INSERT INTO activity_log(user_id,project_id,entity_type,entity_id,action,summary,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$uid,$projectId,$entityType,$entityId,$action,$summary,now()]);
}

function professional_zip_add_tree(ZipArchive $zip,string $source,string $prefix): void
{
    if(!is_dir($source))return;
    $root=rtrim($source,'/\\');
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
    foreach($it as $item){if(!$item->isFile()||$item->isLink())continue;$path=$item->getPathname();$rel=str_replace('\\','/',substr($path,strlen($root)+1));if(!$zip->addFile($path,trim($prefix,'/').'/'.$rel))throw new RuntimeException('افزودن فایل به Backup ناموفق بود: '.$rel);}
}

function professional_remove_sqlite_snapshot(string $path): void
{
    foreach([$path,$path.'-wal',$path.'-shm']as$file)if(is_file($file))@unlink($file);
}

function professional_sqlite_backup_snapshot(string $sourcePath,string $snapshotPath): void
{
    if(!class_exists('SQLite3')||!method_exists('SQLite3','backup')){
        throw new RuntimeException('افزونه SQLite3 با قابلیت Backup روی سرور فعال نیست.');
    }
    $source=null;$destination=null;
    try{
        $source=new SQLite3($sourcePath,SQLITE3_OPEN_READONLY);
        $source->busyTimeout(5000);
        $destination=new SQLite3($snapshotPath,SQLITE3_OPEN_READWRITE|SQLITE3_OPEN_CREATE);
        $destination->busyTimeout(5000);
        if(!$source->backup($destination))throw new RuntimeException('SQLite3::backup ناموفق بود: '.$source->lastErrorMsg());
    }finally{
        if($destination instanceof SQLite3)$destination->close();
        if($source instanceof SQLite3)$source->close();
    }
}

function professional_create_sqlite_snapshot(PDO $db,array $config,string $snapshotPath): void
{
    if($db->inTransaction())throw new RuntimeException('در هنگام تراکنش فعال نمی‌توان Backup پیش از بروزرسانی ساخت.');
    $sourcePath=(string)$config['db_path'];
    if(!is_file($sourcePath))throw new RuntimeException('فایل دیتابیس پیدا نشد.');
    try{
        // A fresh connection avoids pending statements on the request connection.
        $snapshotDb=new PDO('sqlite:'.$sourcePath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $snapshotDb->exec('PRAGMA busy_timeout = 5000');
        $quoted="'".str_replace("'","''",$snapshotPath)."'";
        $snapshotDb->exec('VACUUM INTO '.$quoted);
        $snapshotDb=null;
    }catch(Throwable $vacuumError){
        $snapshotDb=null;
        professional_remove_sqlite_snapshot($snapshotPath);
        try{professional_sqlite_backup_snapshot($sourcePath,$snapshotPath);}
        catch(Throwable $backupError){
            throw new RuntimeException('VACUUM INTO: '.$vacuumError->getMessage().'؛ SQLite Backup: '.$backupError->getMessage(),0,$backupError);
        }
    }
}

function professional_create_backup(PDO $db,array $config): array
{
    $previous=null;
    try{if(function_exists('mininote_runtime_exclusive'))$previous=mininote_runtime_exclusive($config);return professional_create_backup_locked($db,$config);}
    catch(Throwable $e){return [false,'پشتیبان‌گیری انجام نشد؛ درخواست دیگری فعال است یا فضای ذخیره در دسترس نیست.'];}
    finally{if($previous!==null)mininote_runtime_release($previous);}
}
function professional_create_backup_locked(PDO $db,array $config): array
{
    if(!class_exists('ZipArchive'))return [false,'افزونه ZipArchive روی PHP فعال نیست.'];
    $dir=(string)$config['backup_path'];ensure_private_dir($dir);
    $cap=max(1048576,(int)($config['max_restore_bytes']??4294967296));
    $total=(int)@filesize($config['db_path'])+(int)@filesize($config['db_path'].'-wal');$entries=2;
    try{
        foreach(['upload_path','public_file_path','plugin_path'] as $key){
            $path=(string)$config[$key];if(!is_dir($path))continue;
            foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS)) as $file){
                if($file->isLink()||!$file->isFile())continue;
                $total+=$file->getSize();$entries++;
                if($total>$cap||$entries>200000)return [false,'حجم یا تعداد فایل‌ها بالاتر از سقف بازیابی است.'];
            }
        }
        $free=disk_free_space($dir);
        if($total>$cap||($free!==false&&$free<$total+(int)@filesize($config['db_path'])+16777216))return [false,'سقف بازیابی یا فضای آزاد برای ساخت نسخهٔ قابل بازیابی کافی نیست.'];
    }catch(Throwable $e){return [false,'برآورد ظرفیت پشتیبان ممکن نشد.'];}
    $nonce=bin2hex(random_bytes(6));$name='mininote-backup-'.date('Ymd-His').'-'.substr($nonce,0,8).'.zip';$path=$dir.DIRECTORY_SEPARATOR.$name;$pending=$path.'.pending';$dbSnapshot=$dir.DIRECTORY_SEPARATOR.'.database-'.$nonce.'.sqlite';
    try{
        professional_create_sqlite_snapshot($db,$config,$dbSnapshot);
        $checkDb=new PDO('sqlite:'.$dbSnapshot,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$quick=(string)$checkDb->query('PRAGMA quick_check')->fetchColumn();$checkDb=null;if(strtolower($quick)!=='ok')throw new RuntimeException('Snapshot دیتابیس سالم نیست.');@chmod($dbSnapshot,0600);
    }catch(Throwable $e){professional_remove_sqlite_snapshot($dbSnapshot);return [false,'ساخت Snapshot سازگار دیتابیس ناموفق بود: '.$e->getMessage()];}
    $zip=new ZipArchive();if($zip->open($pending,ZipArchive::CREATE|ZipArchive::EXCL)!==true){professional_remove_sqlite_snapshot($dbSnapshot);return [false,'ساخت فایل Backup ممکن نشد.'];}
    try{
        if(!is_file($dbSnapshot)||!$zip->addFile($dbSnapshot,'data/database/app.sqlite'))throw new RuntimeException('دیتابیس به Backup اضافه نشد.');
        professional_zip_add_tree($zip,(string)$config['upload_path'],'data/uploads/projects');
        professional_zip_add_tree($zip,(string)$config['public_file_path'],'data/public-files');
        professional_zip_add_tree($zip,(string)$config['plugin_path'],'data/plugins');
        $manifest=['app'=>'mininote','product'=>'MiniNote PHP Workspace','backup_version'=>2,'version'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')),'app_version'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')),'created_at'=>date(DATE_ATOM),'db_file'=>'data/database/app.sqlite','contains'=>['database','private_uploads','public_files','plugins']];
        // v1.6.7 — the schema version lets professional_restore_backup() refuse
        // restores from a newer release.
        try{$svRow=$db->query("SELECT meta_value FROM app_meta WHERE meta_key='schema_version' LIMIT 1");$manifest['schema_version']=$svRow?(int)$svRow->fetchColumn():0;}catch(Throwable $ignored){$manifest['schema_version']=0;}
        $manifestJson=json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);if(!is_string($manifestJson)||!$zip->addFromString('backup-manifest.json',$manifestJson))throw new RuntimeException('Manifest به Backup اضافه نشد.');
        if(!$zip->close())throw new RuntimeException('نهایی‌سازی ZIP ناموفق بود.');
        $verify=new ZipArchive();if($verify->open($pending)!==true)throw new RuntimeException('خواندن پشتیبان برای هش ناموفق بود.');
        $manifest['backup_version']=3;$manifest['files']=[];
        for($i=0;$i<$verify->numFiles;$i++){$entry=(string)$verify->getNameIndex($i);if($entry==='backup-manifest.json'||str_ends_with($entry,'/'))continue;$in=$verify->getStream($entry);if(!$in)throw new RuntimeException('خواندن محتوای پشتیبان ناموفق بود.');$hash=hash_init('sha256');hash_update_stream($hash,$in);fclose($in);$manifest['files'][$entry]=hash_final($hash);}
        if(!$verify->addFromString('backup-manifest.json',json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))||!$verify->close())throw new RuntimeException('ثبت هش پشتیبان ناموفق بود.');
        $check=new ZipArchive();if($check->open($pending,ZipArchive::CHECKCONS)!==true){@unlink($pending);throw new RuntimeException('فایل Backup نهایی معتبر نیست.');}if(!advanced_safe_zip_entries($check,200000,$cap,$cap)){ $check->close();throw new RuntimeException('پشتیبان از حدود بازگردانی عبور کرد.'); }$dbEntry=$check->locateName('data/database/app.sqlite');$manifestEntry=$check->locateName('backup-manifest.json');$check->close();if($dbEntry===false||$manifestEntry===false)throw new RuntimeException('Backup اجزای الزامی را ندارد.');
        if(!@rename($pending,$path))throw new RuntimeException('انتشار اتمیک فایل Backup ناموفق بود.');@chmod($path,0600);professional_remove_sqlite_snapshot($dbSnapshot);return [true,$name];
    }catch(Throwable $e){try{$zip->close();}catch(Throwable $ignored){}@unlink($pending);professional_remove_sqlite_snapshot($dbSnapshot);return [false,'ساخت Backup ناموفق بود: '.$e->getMessage()];}
}

function professional_backup_files(array $config): array
{
    $dir=(string)$config['backup_path'];if(!is_dir($dir))return [];$rows=[];
    foreach(glob($dir.DIRECTORY_SEPARATOR.'mininote-backup-*.zip')?:[] as$p){if(!is_file($p))continue;$rows[]=['name'=>basename($p),'size'=>(int)filesize($p),'mtime'=>(int)filemtime($p)];}
    usort($rows,fn($a,$b)=>$b['mtime']<=>$a['mtime']);return $rows;
}

function professional_backup_path(array $config,string $name): ?string
{
    if(!preg_match('/^mininote-backup-[0-9]{8}-[0-9]{6}(?:-[a-f0-9]{8})?\.zip$/',$name))return null;$p=rtrim((string)$config['backup_path'],'/\\').DIRECTORY_SEPARATOR.$name;return is_file($p)?$p:null;
}

function professional_delete_backup(array $config,string $name): bool
{
    $p=professional_backup_path($config,$name);return $p?@unlink($p):false;
}

function professional_project_dependencies(PDO $db,int $projectId): array
{
    $q=$db->prepare('SELECT d.stage_id,d.depends_on_stage_id,a.title stage_title,b.title depends_title,b.is_done depends_done FROM project_stage_dependencies d JOIN project_stages a ON a.id=d.stage_id JOIN project_stages b ON b.id=d.depends_on_stage_id WHERE a.project_id=? AND b.project_id=? ORDER BY a.position,b.position');$q->execute([$projectId,$projectId]);return $q->fetchAll();
}

function professional_stage_blocked(PDO $db,int $stageId): bool
{
    $q=$db->prepare('SELECT COUNT(*) FROM project_stage_dependencies d JOIN project_stages p ON p.id=d.depends_on_stage_id WHERE d.stage_id=? AND p.is_done=0');$q->execute([$stageId]);return (int)$q->fetchColumn()>0;
}

function professional_dependency_would_cycle(PDO $db,int $stageId,int $dependsOn): bool
{
    if($stageId<1||$dependsOn<1||$stageId===$dependsOn)return true;
    $todo=[$dependsOn];$seen=[];$q=$db->prepare('SELECT depends_on_stage_id FROM project_stage_dependencies WHERE stage_id=?');
    while($todo){$current=(int)array_pop($todo);if($current===$stageId)return true;if(isset($seen[$current]))continue;$seen[$current]=1;$q->execute([$current]);foreach($q as$row)$todo[]=(int)$row['depends_on_stage_id'];}
    return false;
}

function professional_security_checks(array $config): array
{
    $https=mininote_request_is_https($config);
    $storage=storage_status($config);
    return [
        ['HTTPS',$https?'فعال':'غیرفعال',$https],
        ['Private storage',$storage['outside_webroot']?'خارج Web Root':'داخل Web Root',(bool)$storage['outside_webroot']],
        ['Secure storage write',$storage['writable']?'قابل نوشتن':'خطا',(bool)$storage['writable']],
        ['PDO SQLite',extension_loaded('pdo_sqlite')?'فعال':'غیرفعال',extension_loaded('pdo_sqlite')],
        ['ZipArchive',class_exists('ZipArchive')?'فعال':'غیرفعال',class_exists('ZipArchive')],
        ['cURL',function_exists('curl_init')?'فعال':'غیرفعال',function_exists('curl_init')],
        ['random_bytes',function_exists('random_bytes')?'فعال':'غیرفعال',function_exists('random_bytes')],
    ];
}


function professional_collect_entity(PDO $db,int $uid,string $type,int $id): ?array
{
    $cfg=professional_entity_config($type);if(!$cfg)return null;[$table,$titleCol]=$cfg;$q=$db->prepare("SELECT * FROM $table WHERE id=? AND user_id=?");$q->execute([$id,$uid]);$row=$q->fetch();if(!$row)return null;
    professional_snapshot_entity($db,$uid,$type,$id);
    $v=$db->prepare('SELECT snapshot_json FROM entity_versions WHERE user_id=? AND entity_type=? AND entity_id=? ORDER BY id DESC LIMIT 1');$v->execute([$uid,$type,$id]);$payload=json_decode((string)$v->fetchColumn(),true);if(!is_array($payload))$payload=['entity'=>$row];
    if($type==='note'&&function_exists('note_html_schema')){
        $doc=$db->prepare('SELECT * FROM note_html_documents WHERE note_id=?');$doc->execute([$id]);
        if($docRow=$doc->fetch())$payload['note_html_documents']=[$docRow];
    }
    return ['title'=>(string)($row[$titleCol]??''),'payload'=>$payload];
}

function professional_trash_entity(PDO $db,int $uid,string $type,int $id): bool
{
    $cfg=professional_entity_config($type);if(!$cfg||$id<1)return false;[$table]=$cfg;
    try{
        db_begin_write_transaction($db);
        $data=professional_collect_entity($db,$uid,$type,$id);if(!$data)throw new RuntimeException('entity missing');
        $json=json_encode($data['payload'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if($json===false)throw new RuntimeException('snapshot encoding failed');
        $db->prepare('INSERT INTO trash_bin(user_id,entity_type,entity_id,title,payload_json,deleted_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$type,$id,$data['title'],$json,now()]);
        $delete=$db->prepare("DELETE FROM $table WHERE id=? AND user_id=?");$delete->execute([$id,$uid]);
        if($delete->rowCount()!==1)throw new RuntimeException('entity delete failed');
        $db->commit();return true;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();return false;}
}

function professional_insert_snapshot_row(PDO $db,string $table,array $row): bool
{
    if(!$row)return false;$cols=[];foreach($db->query('PRAGMA table_info('.$table.')')?:[] as$c)$cols[(string)$c['name']]=true;$use=array_values(array_filter(array_keys($row),fn($k)=>isset($cols[$k])));if(!$use)return false;
    $sql='INSERT INTO '.$table.'('.implode(',',$use).') VALUES('.implode(',',array_fill(0,count($use),'?')).')';$vals=array_map(fn($k)=>$row[$k],$use);$db->prepare($sql)->execute($vals);return true;
}

function professional_restore_trash(PDO $db,int $uid,int $trashId): array
{
    $q=$db->prepare('SELECT * FROM trash_bin WHERE id=? AND user_id=?');$q->execute([$trashId,$uid]);$t=$q->fetch();if(!$t)return [false,'مورد سطل زباله پیدا نشد.'];$payload=json_decode((string)$t['payload_json'],true);if(!is_array($payload)||empty($payload['entity']))return [false,'Snapshot سطل زباله معتبر نیست.'];
    $type=(string)$t['entity_type'];$cfg=professional_entity_config($type);if(!$cfg)return [false,'نوع موجودیت پشتیبانی نمی‌شود.'];[$table]=$cfg;
    $exists=$db->prepare("SELECT 1 FROM $table WHERE id=?");$exists->execute([(int)$t['entity_id']]);if($exists->fetchColumn())return [false,'شناسه اصلی دوباره استفاده شده است؛ بازیابی خودکار متوقف شد.'];
    db_begin_write_transaction($db);try{
        professional_insert_snapshot_row($db,$table,$payload['entity']);
        $plans=[];
        if($type==='note'){$plans=[['note_media','note_media'],['project_stage_note_links','stage_note_links']];if(!empty($payload['work_notes']))$plans[]=['work_notes','work_notes'];if(!empty($payload['note_html_documents']))$plans[]=['note_html_documents','note_html_documents'];}
        elseif($type==='checklist')$plans=[['checklist_items','items'],['project_stage_checklist_links','stage_checklist_links'],['project_stage_checklist_items','stage_checklist_items']];
        elseif($type==='template')$plans=[['workflow_template_stages','items'],['project_stage_template_links','stage_template_links'],['project_stage_template_items','stage_template_items']];
        elseif($type==='project')$plans=[['project_stages','stages'],['project_supplemental_notes','supplements'],['project_files','project_files'],['project_stage_note_links','stage_note_links'],['project_stage_template_links','stage_template_links'],['project_stage_template_items','stage_template_items'],['project_stage_checklist_links','stage_checklist_links'],['project_stage_checklist_items','stage_checklist_items'],['project_stage_dependencies','stage_dependencies'],['project_stage_comments','stage_comments']];
        if(!empty($payload['favorite_tasks']))$plans[]=['favorite_tasks','favorite_tasks'];
        foreach($plans as[$tbl,$key]){
            $pending=array_values($payload[$key]??[]);$passes=0;
            while($pending&&$passes<count($payload[$key]??[])+1){$passes++;$next=[];$progress=0;foreach($pending as$row){try{professional_insert_snapshot_row($db,$tbl,$row);$progress++;}catch(Throwable $ignored){$next[]=$row;}}if($progress===0)break;$pending=$next;}
            if($pending)throw new RuntimeException('بخشی از روابط '.$tbl.' قابل بازیابی نبود؛ هیچ تغییر ناقصی ذخیره نشد.');
        }
        $db->prepare('DELETE FROM trash_bin WHERE id=? AND user_id=?')->execute([$trashId,$uid]);$db->commit();return [true,'مورد از سطل زباله بازگردانی شد.'];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();return [false,'بازیابی انجام نشد: '.$e->getMessage()];}
}


function professional_purge_trash(PDO $db,array $config,int $uid,int $trashId): array
{
    $q=$db->prepare('SELECT * FROM trash_bin WHERE id=? AND user_id=?');$q->execute([$trashId,$uid]);$trash=$q->fetch();
    if(!$trash)return [false,'مورد سطل زباله پیدا نشد.'];
    $payload=json_decode((string)$trash['payload_json'],true);if(!is_array($payload))$payload=[];
    $type=(string)$trash['entity_type'];$entityId=(int)$trash['entity_id'];$media=[];$files=[];
    if($type==='note'){$media['note']=[$entityId];}
    elseif($type==='link'){$media['link']=[$entityId];}
    elseif($type==='checklist'){$media['checklist']=[$entityId];$media['checklist_item']=array_map(static fn($r)=>(int)($r['id']??0),(array)($payload['items']??[]));}
    elseif($type==='template'){$media['template']=[$entityId];$media['template_stage']=array_map(static fn($r)=>(int)($r['id']??0),(array)($payload['items']??[]));}
    elseif($type==='project'){
        $media['project']=[$entityId];$media['project_stage']=array_map(static fn($r)=>(int)($r['id']??0),(array)($payload['stages']??[]));
        $media['project_supplement']=array_map(static fn($r)=>(int)($r['id']??0),(array)($payload['supplements']??[]));
        $media['project_template_item']=array_map(static fn($r)=>(int)($r['id']??0),(array)($payload['stage_template_items']??[]));
        $media['project_checklist_item']=array_map(static fn($r)=>(int)($r['id']??0),(array)($payload['stage_checklist_items']??[]));
        foreach((array)($payload['project_files']??[]) as$row)if(!empty($row['stored_name']))$files[]=(string)$row['stored_name'];
    }
    try{
        $db->beginTransaction();
        foreach($media as$mediaType=>$ids){$del=$db->prepare('DELETE FROM entity_media_links WHERE entity_type=? AND entity_id=?');foreach(array_unique(array_filter($ids))as$id)$del->execute([$mediaType,$id]);}
        if($type==='note'&&function_exists('work_publication'))$db->prepare("DELETE FROM work_publications WHERE user_id=? AND kind='note' AND entity_id=?")->execute([$uid,$entityId]);
        $db->prepare('DELETE FROM public_shares WHERE user_id=? AND entity_type=? AND entity_id=?')->execute([$uid,$type,$entityId]);
        $db->prepare('DELETE FROM public_listings WHERE user_id=? AND entity_type=? AND entity_id=?')->execute([$uid,$type,$entityId]);
        $db->prepare('DELETE FROM public_feedback WHERE user_id=? AND entity_type=? AND entity_id=?')->execute([$uid,$type,$entityId]);
        $db->prepare('DELETE FROM entity_versions WHERE user_id=? AND entity_type=? AND entity_id=?')->execute([$uid,$type,$entityId]);
        $db->prepare('DELETE FROM trash_bin WHERE id=? AND user_id=?')->execute([$trashId,$uid]);
        $db->commit();
        foreach(array_unique($files)as$stored){$ref=$db->prepare('SELECT (SELECT COUNT(*) FROM project_files WHERE stored_name=?)+(SELECT COUNT(*) FROM user_files WHERE stored_name=?)');$ref->execute([$stored,$stored]);if((int)$ref->fetchColumn()===0){$path=ensure_upload_dir($config).DIRECTORY_SEPARATOR.basename($stored);if(is_file($path))@unlink($path);}}
        return [true,'Snapshot و فایل‌های بدون مرجع برای همیشه حذف شدند.'];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();return [false,'حذف دائمی انجام نشد؛ Snapshot حفظ شد.'];}
}

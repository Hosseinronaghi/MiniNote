<?php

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
    } elseif($type==='note'){
        $s=$db->prepare('SELECT * FROM note_media WHERE note_id=? ORDER BY id');$s->execute([$id]);$snapshot['note_media']=$s->fetchAll();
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
    $json=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false)return;
    $last=$db->prepare('SELECT snapshot_json FROM entity_versions WHERE user_id=? AND entity_type=? AND entity_id=? ORDER BY id DESC LIMIT 1');$last->execute([$uid,$type,$id]);
    if((string)$last->fetchColumn()===$json)return;
    $db->prepare('INSERT INTO entity_versions(user_id,entity_type,entity_id,title,snapshot_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$type,$id,(string)($row[$titleCol]??''),$json,now()]);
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
    foreach($it as $item){if(!$item->isFile())continue;$path=$item->getPathname();$rel=str_replace('\\','/',substr($path,strlen($root)+1));$zip->addFile($path,trim($prefix,'/').'/'.$rel);}
}

function professional_create_backup(PDO $db,array $config): array
{
    if(!class_exists('ZipArchive'))return [false,'افزونه ZipArchive روی PHP فعال نیست.'];
    $dir=(string)$config['backup_path'];ensure_private_dir($dir);
    try{$db->exec('PRAGMA wal_checkpoint(FULL)');}catch(Throwable $e){}
    $name='mininote-backup-'.date('Ymd-His').'.zip';$path=$dir.DIRECTORY_SEPARATOR.$name;
    $zip=new ZipArchive();if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)return [false,'ساخت فایل Backup ممکن نشد.'];
    $dbPath=(string)$config['db_path'];if(is_file($dbPath))$zip->addFile($dbPath,'data/database/app.sqlite');
    professional_zip_add_tree($zip,(string)$config['upload_path'],'data/uploads/projects');
    $manifest=['product'=>'MiniNote PHP Workspace','backup_version'=>1,'created_at'=>date(DATE_ATOM),'app_version'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')),'contains'=>['database','private_uploads']];
    $zip->addFromString('backup-manifest.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    $zip->close();@chmod($path,0600);
    return [true,$name];
}

function professional_backup_files(array $config): array
{
    $dir=(string)$config['backup_path'];if(!is_dir($dir))return [];$rows=[];
    foreach(glob($dir.DIRECTORY_SEPARATOR.'mininote-backup-*.zip')?:[] as$p){if(!is_file($p))continue;$rows[]=['name'=>basename($p),'size'=>(int)filesize($p),'mtime'=>(int)filemtime($p)];}
    usort($rows,fn($a,$b)=>$b['mtime']<=>$a['mtime']);return $rows;
}

function professional_backup_path(array $config,string $name): ?string
{
    if(!preg_match('/^mininote-backup-[0-9]{8}-[0-9]{6}\.zip$/',$name))return null;$p=rtrim((string)$config['backup_path'],'/\\').DIRECTORY_SEPARATOR.$name;return is_file($p)?$p:null;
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

function professional_security_checks(array $config): array
{
    $https=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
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
    return ['title'=>(string)($row[$titleCol]??''),'payload'=>$payload];
}

function professional_trash_entity(PDO $db,int $uid,string $type,int $id): bool
{
    $data=professional_collect_entity($db,$uid,$type,$id);if(!$data)return false;$json=json_encode($data['payload'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if($json===false)return false;
    $db->prepare('INSERT INTO trash_bin(user_id,entity_type,entity_id,title,payload_json,deleted_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$type,$id,$data['title'],$json,now()]);return true;
}

function professional_insert_snapshot_row(PDO $db,string $table,array $row): bool
{
    if(!$row)return false;$cols=[];foreach($db->query('PRAGMA table_info('.$table.')')?:[] as$c)$cols[(string)$c['name']]=true;$use=array_values(array_filter(array_keys($row),fn($k)=>isset($cols[$k])));if(!$use)return false;
    $sql='INSERT OR REPLACE INTO '.$table.'('.implode(',',$use).') VALUES('.implode(',',array_fill(0,count($use),'?')).')';$vals=array_map(fn($k)=>$row[$k],$use);$db->prepare($sql)->execute($vals);return true;
}

function professional_restore_trash(PDO $db,int $uid,int $trashId): array
{
    $q=$db->prepare('SELECT * FROM trash_bin WHERE id=? AND user_id=?');$q->execute([$trashId,$uid]);$t=$q->fetch();if(!$t)return [false,'مورد سطل زباله پیدا نشد.'];$payload=json_decode((string)$t['payload_json'],true);if(!is_array($payload)||empty($payload['entity']))return [false,'Snapshot سطل زباله معتبر نیست.'];
    $type=(string)$t['entity_type'];$cfg=professional_entity_config($type);if(!$cfg)return [false,'نوع موجودیت پشتیبانی نمی‌شود.'];[$table]=$cfg;
    $exists=$db->prepare("SELECT 1 FROM $table WHERE id=?");$exists->execute([(int)$t['entity_id']]);if($exists->fetchColumn())return [false,'شناسه اصلی دوباره استفاده شده است؛ بازیابی خودکار متوقف شد.'];
    $db->beginTransaction();try{
        professional_insert_snapshot_row($db,$table,$payload['entity']);
        $plans=[];
        if($type==='note')$plans=[['note_media','note_media'],['project_stage_note_links','stage_note_links']];
        elseif($type==='checklist')$plans=[['checklist_items','items'],['project_stage_checklist_links','stage_checklist_links'],['project_stage_checklist_items','stage_checklist_items']];
        elseif($type==='template')$plans=[['workflow_template_stages','items'],['project_stage_template_links','stage_template_links'],['project_stage_template_items','stage_template_items']];
        elseif($type==='project')$plans=[['project_stages','stages'],['project_supplemental_notes','supplements'],['project_files','project_files'],['project_stage_note_links','stage_note_links'],['project_stage_template_links','stage_template_links'],['project_stage_template_items','stage_template_items'],['project_stage_checklist_links','stage_checklist_links'],['project_stage_checklist_items','stage_checklist_items']];
        foreach($plans as[$tbl,$key]){
            $pending=array_values($payload[$key]??[]);$passes=0;
            while($pending&&$passes<12){$passes++;$next=[];$progress=0;foreach($pending as$row){try{professional_insert_snapshot_row($db,$tbl,$row);$progress++;}catch(Throwable $ignored){$next[]=$row;}}if($progress===0)break;$pending=$next;}
        }
        $db->prepare('DELETE FROM trash_bin WHERE id=? AND user_id=?')->execute([$trashId,$uid]);$db->commit();return [true,'مورد از سطل زباله بازگردانی شد.'];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();return [false,'بازیابی انجام نشد: '.$e->getMessage()];}
}

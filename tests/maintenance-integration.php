<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$root=dirname(__DIR__);foreach(['db','storage','functions','runtime','network','professional','advanced','maintenance'] as $file)require_once $root.'/app/'.$file.'.php';
function mininote_log_event(...$args): void {}
$dir=sys_get_temp_dir().'/mininote-maintenance-'.bin2hex(random_bytes(6));$config=['data_path'=>$dir,'db_path'=>$dir.'/database/app.sqlite','backup_path'=>$dir.'/backups','upload_path'=>$dir.'/uploads','public_file_path'=>$dir.'/public','plugin_path'=>$dir.'/plugins'];foreach([$dir,dirname($config['db_path']),$config['backup_path'],$config['upload_path'],$config['public_file_path'],$config['plugin_path']] as $p)ensure_private_dir($p);
$check=fn($ok,$msg)=>$ok?:throw new RuntimeException($msg);
try{
    $db=db($config['db_path']);initialize_schema($db);professional_initialize_schema($db);$db->exec('CREATE TABLE app_meta(meta_key TEXT PRIMARY KEY,meta_value TEXT NOT NULL)');$db->exec("INSERT INTO app_meta VALUES('schema_version','180'),('backup_keep_count','2')");mininote_runtime_enter($config);
    $result=maintenance_backup($db,$config,true);$check($result['ok'],'Backup failed');$files=professional_backup_files($config);$check(count($files)===1,'No backup found');$result=maintenance_backup($db,$config,false);$check($result['ok']&&!empty($result['skipped']),'Scheduler ignored interval');
    foreach(['20000101-000000','20000102-000000','20000103-000000'] as $name){$p=$config['backup_path'].'/mininote-backup-'.$name.'.zip';file_put_contents($p,'old fixture');touch($p,time()-100000);}
    $result=maintenance_backup($db,$config,true);$check($result['ok'],'Retention backup failed');$check(count(professional_backup_files($config))===2,'Retention kept incorrect count');$check(is_file($config['backup_path'].'/'.$result['name']),'Retention deleted newest backup');
    $lock=fopen($dir.'/.maintenance.lock','c');flock($lock,LOCK_EX);$result=maintenance_backup($db,$config,true);$check(!$result['ok'],'Concurrent maintenance accepted');flock($lock,LOCK_UN);fclose($lock);echo "Maintenance passed: scheduled interval, real SQLite backup, retention and concurrent-run lock\n";
}finally{if(isset($GLOBALS['mininote_runtime_lock'])){fclose($GLOBALS['mininote_runtime_lock']);unset($GLOBALS['mininote_runtime_lock']);}$db=null;mininote_remove_path($dir);}

<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$root=dirname(__DIR__);
foreach(['storage','db','functions','network','runtime','professional','advanced','restore'] as $file)require_once $root.'/app/'.$file.'.php';
function mininote_log_event(...$args): void{}
$dir=sys_get_temp_dir().'/mininote-restore-test-'.bin2hex(random_bytes(6));mkdir($dir,0700);
$config=['data_path'=>$dir.'/runtime','db_path'=>$dir.'/state/custom.sqlite','upload_path'=>$dir.'/files/custom','public_file_path'=>$dir.'/public-custom','plugin_path'=>$dir.'/extensions-custom','backup_path'=>$dir.'/backups'];
foreach([$config['data_path'],dirname($config['db_path']),$config['upload_path'],$config['public_file_path'],$config['plugin_path'],$config['backup_path']] as $d)ensure_private_dir($d);
$check=static function(bool $ok,string $message): void{if(!$ok)throw new RuntimeException($message);};
$targets=mininote_restore_targets($config);$db=null;
try{
    $db=db($config['db_path']);initialize_schema($db);professional_initialize_schema($db);$ts=now();
    $db->exec('CREATE TABLE IF NOT EXISTS app_meta(meta_key TEXT PRIMARY KEY,meta_value TEXT NOT NULL)');$db->exec("INSERT INTO app_meta VALUES('schema_version','164')");
    $db->prepare('INSERT INTO users(username,password_hash,display_name,created_at) VALUES(?,?,?,?)')->execute(['fixture','hash','Fixture',$ts]);
    $db->prepare('INSERT INTO notes(user_id,title,body,category,created_at,updated_at) VALUES(1,?,?,?,?,?)')->execute(['Backup note','body','General',$ts,$ts]);
    foreach($targets as $live)file_put_contents($live.'/item.txt','backup file');
    mininote_runtime_enter($config);[$ok,$name]=professional_create_backup($db,$config);$check($ok,$name);
    $z=new ZipArchive();$check($z->open($config['backup_path'].'/'.$name)===true,'Open backup');$manifest=json_decode($z->getFromName('backup-manifest.json'),true);$check($manifest['backup_version']===3&&isset($manifest['files']['data/database/app.sqlite']),'Complete backup hashes missing');$z->close();
    $setLive=static function()use($db,$targets):void{$db->exec("UPDATE notes SET title='Current note'");foreach($targets as $live){file_put_contents($live.'/item.txt','current file');file_put_contents($live.'/extra.txt','current extra');}};
    $assertLive=static function()use($db,$targets,$check):void{$check($db->query('SELECT title FROM notes')->fetchColumn()==='Current note','Database changed after failed restore');foreach($targets as $live)$check(file_get_contents($live.'/item.txt')==='current file'&&is_file($live.'/extra.txt'),'Live files lost on rollback');};
    $setLive();
    // Force a database failure after every filesystem rename has completed.
    $db->exec("CREATE TEMP TRIGGER fail_commit BEFORE INSERT ON main.app_meta WHEN NEW.meta_key='restore_commit_token' BEGIN SELECT RAISE(ABORT,'fault injection'); END");
    [$ok]=professional_restore_backup($config,$db,$name);$check(!$ok,'Injected commit failure accepted');$assertLive();$check(!is_file(mininote_restore_journal_path($config)),'Rollback journal not resolved');$db->exec('DROP TRIGGER fail_commit');
    // Force a rename failure in the real function, without production test hooks.
    $source=file_get_contents($root.'/app/restore.php');$start=strpos($source,'function professional_restore_backup(');
    eval('namespace RestoreFault; use \\PDO; use \\ZipArchive; use \\Throwable; use \\RuntimeException; use \\InvalidArgumentException; function rename($a,$b){if(str_contains($a,".restore-new-"))return false;return \\rename($a,$b);}'.substr($source,$start));
    [$ok]=RestoreFault\professional_restore_backup($config,$db,$name);$check(!$ok,'Injected rename failure accepted');$assertLive();
    // Simulate a dead process after one old directory moved, before DB commit.
    $token=bin2hex(random_bytes(12));$had=[];foreach($targets as $key=>$live){$had[$key]=true;mkdir($live.'.restore-new-'.$token,0700);file_put_contents($live.'.restore-new-'.$token.'/item.txt','new incomplete');}
    mininote_restore_journal($config,['token'=>$token,'targets'=>$targets,'had_live'=>$had]);$first=reset($targets);rename($first,$first.'.restore-old-'.$token);
    $check(!mininote_restore_recover($config,$db),'Incomplete restore considered committed');$assertLive();
    // If SQLite committed but cleanup was interrupted, keep installed files.
    $token=bin2hex(random_bytes(12));$had=[];foreach($targets as $key=>$live){$had[$key]=true;mkdir($live.'.restore-new-'.$token,0700);file_put_contents($live.'.restore-new-'.$token.'/item.txt','committed file');}
    mininote_restore_journal($config,['token'=>$token,'targets'=>$targets,'had_live'=>$had]);
    foreach($targets as $live){rename($live,$live.'.restore-old-'.$token);rename($live.'.restore-new-'.$token,$live);}
    $db->prepare("INSERT INTO app_meta(meta_key,meta_value) VALUES('restore_commit_token',?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value")->execute([$token]);
    $check(mininote_restore_recover($config,$db),'Committed restore rolled back');foreach($targets as $live)$check(file_get_contents($live.'/item.txt')==='committed file'&&!is_dir($live.'.restore-old-'.$token),'Committed recovery lost files');
    [$ok,$message]=professional_restore_backup($config,$db,$name);$check($ok,$message);$check($db->query('SELECT title FROM notes')->fetchColumn()==='Backup note','Data not restored');
    foreach($targets as $live)$check(file_get_contents($live.'/item.txt')==='backup file'&&!file_exists($live.'/extra.txt'),'Custom paths or extra-file cleanup failed');
    $check((int)$db->query('PRAGMA foreign_keys')->fetchColumn()===1&&!$db->query('PRAGMA foreign_key_check')->fetch(),'Foreign keys failed');
    $check((int)$db->query('SELECT session_version FROM users')->fetchColumn()>=1000000000,'Restored sessions not invalidated');
    // Legacy 1.6.6 format already had a manifest; infer schema from its real DB.
    $legacy='mininote-backup-20261021-120000-aabbccdd.zip';copy($config['backup_path'].'/'.$name,$config['backup_path'].'/'.$legacy);$z->open($config['backup_path'].'/'.$legacy);$z->addFromString('backup-manifest.json',json_encode(['product'=>'MiniNote PHP Workspace','backup_version'=>2,'app_version'=>'1.6.6']));$z->close();
    [$ok,$message]=professional_restore_backup($config,$db,$legacy);$check($ok,$message);
    // Untrusted schema claims and tampered payload must both fail before writes.
    $bad='mininote-backup-20261021-120001-aabbccdd.zip';copy($config['backup_path'].'/'.$name,$config['backup_path'].'/'.$bad);$z->open($config['backup_path'].'/'.$bad);$manifest['schema_version']=165;$z->addFromString('backup-manifest.json',json_encode($manifest));$z->close();[$ok]=professional_restore_backup($config,$db,$bad);$check(!$ok,'Mismatched schema accepted');
    $z->open($config['backup_path'].'/'.$bad);$manifest['schema_version']=164;$z->addFromString('backup-manifest.json',json_encode($manifest));$z->addFromString('data/uploads/projects/item.txt','tampered');$z->close();[$ok]=professional_restore_backup($config,$db,$bad);$check(!$ok,'Tampered backup accepted');
    // Empty backed-up roots must clear live files instead of retaining orphans.
    foreach($targets as $live){mininote_remove_path($live);mkdir($live,0700);}
    [$ok,$emptyBackup]=professional_create_backup($db,$config);$check($ok,$emptyBackup);
    foreach($targets as $live)file_put_contents($live.'/orphan.txt','extra');
    [$ok,$message]=professional_restore_backup($config,$db,$emptyBackup);$check($ok,$message);
    foreach($targets as $live)$check(count(scandir($live))===2,'Empty backup retained orphan files');
    // A second request prevents maintenance rather than racing the swap.
    $second=fopen($config['data_path'].'/.runtime.lock','c');$check(flock($second,LOCK_SH|LOCK_NB),'Shared lock setup');
    $blocked=false;try{mininote_runtime_exclusive($config);}catch(RuntimeException $e){$blocked=true;}
    $check($blocked,'Exclusive operation ignored another request');fclose($second);
    echo "Recovery integration passed: custom paths, backup hashes, legacy manifest, rollback after rename/SQL faults, interrupted recovery, sessions and foreign keys\n";
}finally{
    $db=null;if(isset($GLOBALS['mininote_runtime_lock'])){fclose($GLOBALS['mininote_runtime_lock']);unset($GLOBALS['mininote_runtime_lock'],$GLOBALS['mininote_runtime_mode']);}mininote_remove_path($dir);
}

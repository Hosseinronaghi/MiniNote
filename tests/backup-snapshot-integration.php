<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

require dirname(__DIR__).'/app/storage.php';
require dirname(__DIR__).'/app/professional.php';

$dir=sys_get_temp_dir().'/mininote-snapshot-'.bin2hex(random_bytes(6));
if(!mkdir($dir,0700))throw new RuntimeException('Cannot create test directory');
$sourcePath=$dir.'/app.sqlite';
$snapshotPath=$dir.'/snapshot.sqlite';
$fallbackPath=$dir.'/fallback.sqlite';
try{
    $db=new PDO('sqlite:'.$sourcePath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA journal_mode=WAL');
    $db->exec('CREATE TABLE records (value TEXT NOT NULL)');
    $db->exec("INSERT INTO records VALUES ('first'), ('second')");
    professional_create_sqlite_snapshot($db,['db_path'=>$sourcePath],$snapshotPath);
    if(class_exists('SQLite3')&&method_exists('SQLite3','backup')){
        professional_sqlite_backup_snapshot($sourcePath,$fallbackPath);
    }
    foreach([$snapshotPath,$fallbackPath] as $file){
        if(!is_file($file))continue;
        $copy=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        if($copy->query('PRAGMA quick_check')->fetchColumn()!=='ok'||
           (int)$copy->query('SELECT COUNT(*) FROM records')->fetchColumn()!==2){
            throw new RuntimeException('Snapshot failed to retain committed WAL records: '.$file);
        }
        $copy=null;
    }
    if(class_exists('ZipArchive')){
        foreach(['backups','uploads','public-files','plugins'] as $directory)mkdir($dir.'/'.$directory,0700);
        [$ok,$backupName]=professional_create_backup($db,[
            'db_path'=>$sourcePath,'backup_path'=>$dir.'/backups',
            'upload_path'=>$dir.'/uploads','public_file_path'=>$dir.'/public-files',
            'plugin_path'=>$dir.'/plugins',
        ]);
        if(!$ok)throw new RuntimeException('Full backup failed: '.$backupName);
        $zip=new ZipArchive();
        if($zip->open($dir.'/backups/'.$backupName,ZipArchive::CHECKCONS)!==true ||
           $zip->locateName('data/database/app.sqlite')===false ||
           $zip->locateName('backup-manifest.json')===false){
            throw new RuntimeException('Full backup archive is incomplete');
        }
        $zip->close();
    }
    $db->beginTransaction();
    try{professional_create_sqlite_snapshot($db,['db_path'=>$sourcePath],$dir.'/active.sqlite');
        throw new RuntimeException('Active transaction was accepted');
    }catch(RuntimeException $e){if($e->getMessage()==='Active transaction was accepted')throw $e;}
    $db->rollBack();
    echo "SQLite snapshot integration passed\n";
}finally{
    $db=null;
    foreach(glob($dir.'/*')?:[] as $file){
        if(is_dir($file)){foreach(glob($file.'/*')?:[] as $child)@unlink($child);@rmdir($file);}
        else @unlink($file);
    }
    @rmdir($dir);
}

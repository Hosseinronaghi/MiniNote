<?php
function restore_quote_identifier(string $name): string{return '"'.str_replace('"','""',$name).'"';}
function restore_database_schema(PDO $db,string $prefix='main'): array
{
    if(!in_array($prefix,['main','restore_source'],true))throw new InvalidArgumentException('schema');
    $tables=[];
    foreach($db->query("SELECT name FROM $prefix.sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $r){
        $name=(string)$r['name'];$cols=[];
        foreach($db->query('PRAGMA '.$prefix.'.table_info('.restore_quote_identifier($name).')') as $c)$cols[]=(string)$c['name'];
        $tables[$name]=$cols;
    }
    return $tables;
}
// Database rows are restored in one SQLite transaction in the current file.
// Files use a persistent journal; recovery tests the commit token in that same
// transaction to distinguish committed data from an interrupted restore.
function professional_restore_backup(array $config,PDO $db,string $name): array
{
    $previous=null;$stage='';$attached=false;$foreignKeys=1;
    try{
        $previous=mininote_runtime_exclusive($config);
        if(is_file(mininote_restore_journal_path($config)))mininote_restore_recover($config,$db);
        $path=professional_backup_path($config,$name);if(!$path||!class_exists('ZipArchive'))throw new InvalidArgumentException('فایل Backup معتبر پیدا نشد.');
        $z=new ZipArchive();if($z->open($path,ZipArchive::CHECKCONS)!==true)throw new InvalidArgumentException('ZIP پشتیبان سالم نیست.');
        try{
            $cap=max(1048576,(int)($config['max_restore_bytes']??4294967296));
            if(!advanced_safe_zip_entries($z,200000,$cap,$cap))throw new InvalidArgumentException('مسیر، نوع فایل یا حجم Backup مجاز نیست.');
            $raw=$z->getFromName('backup-manifest.json',33554433);
            if(!is_string($raw)||strlen($raw)>33554432)throw new InvalidArgumentException('Manifest پشتیبان معتبر نیست.');
            $manifest=json_decode($raw,true);
            $legacy=is_array($manifest)&&($manifest['product']??'')==='MiniNote PHP Workspace'&&($manifest['backup_version']??0)===2;
            if(!is_array($manifest)||(($manifest['app']??'')!=='mininote'&&!$legacy))throw new InvalidArgumentException('این پشتیبان MiniNote نیست.');
            if(isset($manifest['db_file'])&&$manifest['db_file']!=='data/database/app.sqlite')throw new InvalidArgumentException('مسیر دیتابیس پشتیبان معتبر نیست.');
            $seen=[];$hashes=[];
            for($i=0;$i<$z->numFiles;$i++){
                $n=(string)$z->getNameIndex($i);if(isset($seen[$n]))throw new InvalidArgumentException('مسیر تکراری در ZIP.');$seen[$n]=true;
                if(str_ends_with($n,'/'))continue;
                if($n!=='backup-manifest.json'&&$n!=='data/database/app.sqlite'&&!str_starts_with($n,'data/uploads/projects/')&&!str_starts_with($n,'data/public-files/')&&!str_starts_with($n,'data/plugins/'))throw new InvalidArgumentException('محتوای ناشناخته در ZIP.');
                if($n==='backup-manifest.json')continue;
                $stream=$z->getStream($n);if(!$stream)throw new RuntimeException('خواندن فایل پشتیبان ناموفق بود.');$ctx=hash_init('sha256');hash_update_stream($ctx,$stream);fclose($stream);$hashes[$n]=hash_final($ctx);
            }
            if(($manifest['backup_version']??0)>=3){
                $expected=$manifest['files']??null;if(!is_array($expected)||count($expected)!==count($hashes))throw new InvalidArgumentException('فهرست فایل‌های پشتیبان کامل نیست.');
                foreach($hashes as $n=>$hash)if(!isset($expected[$n])||!is_string($expected[$n])||!hash_equals($hash,$expected[$n]))throw new InvalidArgumentException('هش محتوای پشتیبان مطابقت ندارد.');
            }
            $uncompressed=0;for($i=0;$i<$z->numFiles;$i++)$uncompressed+=(int)($z->statIndex($i)['size']??0);
            $free=disk_free_space((string)$config['backup_path']);
            if($free!==false&&$free<$uncompressed+16777216)throw new InvalidArgumentException('فضای آزاد برای استخراج پشتیبان کافی نیست.');
            $stage=rtrim((string)$config['backup_path'],'/\\').'/.restore-stage-'.bin2hex(random_bytes(12));
            advanced_extract_zip($z,$stage);
        }finally{$z->close();}
        $stagedDb=$stage.'/data/database/app.sqlite';if(!is_file($stagedDb))throw new InvalidArgumentException('دیتابیس داخل پشتیبان نیست.');
        $check=new PDO('sqlite:'.$stagedDb,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        if($check->query('PRAGMA quick_check')->fetchColumn()!=='ok'||$check->query('PRAGMA foreign_key_check')->fetch())throw new InvalidArgumentException('یکپارچگی دیتابیس پشتیبان تأیید نشد.');
        $schema=(int)$check->query("SELECT meta_value FROM app_meta WHERE meta_key='schema_version'")->fetchColumn();
        $current=(int)$db->query("SELECT meta_value FROM app_meta WHERE meta_key='schema_version'")->fetchColumn();
        if($schema<163||$schema>$current||(isset($manifest['schema_version'])&&(int)$manifest['schema_version']!==$schema))throw new InvalidArgumentException('نسخه واقعی دیتابیس با این برنامه یا Manifest سازگار نیست.');
        $check=null;
        // Keep a complete safety backup before changing live records or files.
        [$ok,$safety]=professional_create_backup($db,$config);if(!$ok)throw new RuntimeException('پشتیبان ایمنی قبل از بازیابی ساخته نشد.');
        $targets=mininote_restore_targets($config);
        foreach($targets as $key=>$live){
            foreach($targets as $otherKey=>$other)if($key!==$otherKey&&($live===$other||storage_path_inside($other,$live)))throw new InvalidArgumentException('پوشه‌های بازیابی نباید همپوشانی داشته باشند.');
            foreach([$config['db_path'],$config['backup_path'],$config['data_path'].'/.runtime.lock'] as $protected)if($live===$protected||storage_path_inside($protected,$live))throw new InvalidArgumentException('پوشه بازیابی با مسیر داده‌های سیستمی همپوشانی دارد.');
        }
        $token=bin2hex(random_bytes(12));$had=[];
        foreach($targets as $key=>$live){
            if(is_link($live)||is_file($live))throw new InvalidArgumentException('مقصد فایل‌های بازیابی پوشهٔ معتبر نیست.');
            $had[$key]=is_dir($live);$source=['uploads'=>'uploads/projects','public'=>'public-files','plugins'=>'plugins'][$key];
            ensure_private_dir($live.'.restore-new-'.$token);storage_copy_tree($stage.'/data/'.$source,$live.'.restore-new-'.$token);
        }
        $db->prepare('ATTACH DATABASE ? AS restore_source')->execute([$stagedDb]);$attached=true;
        $sourceTables=restore_database_schema($db,'restore_source');$targetTables=restore_database_schema($db);
        foreach(['users','app_meta','notes','projects','checklists','workflow_templates'] as $required)if(!isset($sourceTables[$required]))throw new InvalidArgumentException('جدول الزامی در پشتیبان وجود ندارد.');
        foreach($sourceTables as $table=>$cols)if(!isset($targetTables[$table])||array_diff($cols,$targetTables[$table]))throw new InvalidArgumentException('ستون یا جدول پشتیبان با برنامه سازگار نیست؛ بازیابی متوقف شد.');
        $foreignKeys=(int)$db->query('PRAGMA foreign_keys')->fetchColumn();$db->exec('PRAGMA foreign_keys=OFF');
        db_begin_write_transaction($db);
        foreach($targetTables as $table=>$cols)$db->exec('DELETE FROM main.'.restore_quote_identifier($table));
        foreach($sourceTables as $table=>$cols){$quoted=implode(',',array_map('restore_quote_identifier',$cols));$id=restore_quote_identifier($table);$db->exec("INSERT INTO main.$id ($quoted) SELECT $quoted FROM restore_source.$id");}
        // Preserve current structure/indexes while restoring older compatible rows.
        $db->prepare("INSERT INTO app_meta(meta_key,meta_value) VALUES('schema_version',?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value")->execute([(string)$current]);
        $db->prepare('UPDATE users SET session_version=?')->execute([random_int(1000000000,PHP_INT_MAX)]);
        if($db->query('PRAGMA foreign_key_check')->fetch())throw new InvalidArgumentException('روابط داده‌های بازگردانی‌شده معتبر نیست.');
        mininote_restore_journal($config,['token'=>$token,'targets'=>$targets,'had_live'=>$had]);
        foreach($targets as $key=>$live){
            if($had[$key]&&!@rename($live,$live.'.restore-old-'.$token))throw new RuntimeException('کنار گذاشتن پوشهٔ فعلی ناموفق بود.');
            if(!@rename($live.'.restore-new-'.$token,$live))throw new RuntimeException('جایگزینی پوشهٔ بازیابی ناموفق بود.');
        }
        $db->prepare("INSERT INTO app_meta(meta_key,meta_value) VALUES('restore_commit_token',?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value")->execute([$token]);
        $db->commit();
        try{mininote_restore_recover($config,$db);}catch(Throwable $cleanup){mininote_log_event($config,'warning','Restore committed; cleanup pending',['detail'=>$cleanup->getMessage()]);}
        return [true,'بازیابی کامل شد؛ نشست‌ها باطل شدند. پشتیبان ایمنی: '.$safety];
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        try{if(is_file(mininote_restore_journal_path($config)))mininote_restore_recover($config,$db);}
        catch(Throwable $recovery){mininote_log_event($config,'error','Restore recovery pending',['detail'=>$recovery->getMessage()]);return [false,'بازیابی ناتمام است؛ دسترسی برنامه تا تکمیل بازگردانی بسته می‌ماند. پوشه‌های بازیابی را حذف نکن.'];}
        mininote_log_event($config,'error','Restore rejected or rolled back',['detail'=>$e->getMessage()]);
        return [false,$e instanceof InvalidArgumentException?$e->getMessage():'بازیابی انجام نشد؛ جزئیات در لاگ خصوصی ثبت شد.'];
    }finally{
        if($db->inTransaction())$db->rollBack();
        if($attached){try{$db->exec('DETACH DATABASE restore_source');}catch(Throwable $ignored){}}
        $db->exec('PRAGMA foreign_keys='.($foreignKeys?'ON':'OFF'));
        if($stage!==''&&is_dir($stage))mininote_remove_path($stage);
        if(isset($targets,$token)&&!is_file(mininote_restore_journal_path($config)))foreach($targets as $live)mininote_remove_path($live.'.restore-new-'.$token);
        if($previous!==null)mininote_runtime_release($previous);
    }
}

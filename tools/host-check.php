<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
$failed=0;$check=function(string $label,bool $ok)use(&$failed):void{fwrite(STDOUT,($ok?'PASS ':'FAIL ').$label.PHP_EOL);if(!$ok)$failed++;};
$check('PHP 8.0+',PHP_VERSION_ID>=80000);foreach(['pdo_sqlite','sqlite3','zip','curl','sodium'] as $extension)$check('PHP extension '.$extension,extension_loaded($extension));
$check('Schema 193',(int)advanced_meta_get($db,'schema_version','0')===193);$check('Foreign keys',$db->query('PRAGMA foreign_key_check')->fetch()===false);$check('SQLite WAL',strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn())==='wal');
foreach(['data_path','backup_path','upload_path','public_file_path','plugin_path'] as $key)$check('Writable '.$key,is_dir($config[$key])&&is_writable($config[$key]));
if(in_array('--tmdb',$argv,true)){try{$result=favorite_tmdb_request($config,'/movie/603',['language'=>'fa-IR']);$check('Live TMDB token and response',(int)($result['id']??0)===603);}catch(Throwable $e){$check('Live TMDB connection',false);fwrite(STDOUT,($e instanceof InvalidArgumentException?$e->getMessage():'Connection failed; inspect private logs.').PHP_EOL);}}
fwrite(STDOUT,'Backups found: '.count(professional_backup_files($config)).PHP_EOL);exit($failed?1:0);

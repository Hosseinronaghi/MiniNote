<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/network.php';require dirname(__DIR__).'/app/functions.php';require dirname(__DIR__).'/app/advanced.php';
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$cfg=['trust_proxy_headers'=>true,'trusted_proxies'=>['127.0.0.1','10.0.0.0/8','2001:db8:1::/48']];
$_SERVER['REMOTE_ADDR']='198.51.100.20';$_SERVER['HTTP_X_FORWARDED_FOR']='203.0.113.99';$assert(mininote_client_ip($cfg)==='198.51.100.20','Direct spoof accepted');
$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_X_FORWARDED_FOR']='203.0.113.99, 198.51.100.20';$assert(mininote_client_ip($cfg)==='198.51.100.20','Left-most spoof trusted');
$_SERVER['HTTP_X_FORWARDED_FOR']='198.51.100.20,10.2.3.4';$assert(mininote_client_ip($cfg)==='198.51.100.20','Trusted chain failed');
$_SERVER['HTTP_X_FORWARDED_FOR']='invalid,10.2.3.4';$assert(mininote_client_ip($cfg)==='127.0.0.1','Malformed chain accepted');
$assert(mininote_ip_in_cidr('2001:db8:1::12','2001:db8:1::/48')&&!mininote_ip_in_cidr('2001:db8:2::12','2001:db8:1::/48'),'IPv6 CIDR failed');
$assert(!mininote_ip_in_cidr('127.0.0.1','127.0.0.1/garbage'),'Invalid CIDR trusted');
$assert(mininote_client_ip(['trust_proxy_headers'=>true])==='127.0.0.1','Missing trust allowlist accepted');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE notes(id INTEGER,title TEXT,body TEXT,user_id INTEGER,updated_at TEXT)');
$db->exec("INSERT INTO notes VALUES(1,'n','[[50%_off!]]',1,'2026'),(2,'n','[[50AAAoff!]]',1,'2026')");
$tokens=token_get_all(file_get_contents(dirname(__DIR__).'/index.php'));$sql=null;
foreach($tokens as $t)if(is_array($t)&&$t[0]===T_CONSTANT_ENCAPSED_STRING&&str_contains($t[1],'SELECT id,title FROM notes')&&str_contains($t[1],'body LIKE ?')){$sql=eval('return '.$t[1].';');break;}
$assert(is_string($sql),'Backlink SQL not found');$q=$db->prepare($sql);$q->execute([1,0,'%[['.like_escape('50%_off!').']]%']);$assert($q->fetchColumn()===1&&!$q->fetch(),'Literal wildcard matching failed');
$path=tempnam(sys_get_temp_dir(),'mininote-package-test-');$z=new ZipArchive();$z->open($path,ZipArchive::OVERWRITE);$z->addFromString('mininote-app/index.php','safe');$z->addFromString('mininote-app/update-manifest.json','{}');$z->close();
try{
 $z->open($path);$manifest=['files'=>['index.php'=>hash('sha256','safe')]];advanced_verify_package_files($z,$manifest,'mininote-app/');
 foreach([[],['files'=>[]],['files'=>['index.php'=>str_repeat('0',64)]],['files'=>['index.php'=>hash('sha256','safe'),'missing.php'=>hash('sha256','x')]]] as $bad){$failed=false;try{advanced_verify_package_files($z,$bad,'mininote-app/');}catch(InvalidArgumentException $e){$failed=true;}$assert($failed,'Incomplete/tampered package accepted');}
 $z->close();$z->open($path);$z->addFromString('mininote-app/extra.php','extra');$z->close();$z->open($path);$failed=false;try{advanced_verify_package_files($z,$manifest,'mininote-app/');}catch(InvalidArgumentException $e){$failed=true;}$assert($failed,'Unlisted executable accepted');$z->close();
}finally{unlink($path);}
echo "Hardening integration passed: trusted proxies/IPv6, real backlink SQL/literal wildcards, complete package hashes and tamper rejection\n";

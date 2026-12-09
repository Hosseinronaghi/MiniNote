<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/release_signatures.php';
function signature_check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$keypair=sodium_crypto_sign_keypair();$public=sodium_crypto_sign_publickey($keypair);$secret=sodium_crypto_sign_secretkey($keypair);$config=['update_trusted_keys'=>['fixture'=>base64_encode($public)]];
$path=tempnam(sys_get_temp_dir(),'mininote-signature-');
try{
    $manifest=['app'=>'MiniNote','version'=>'1.8.0','schema_version'=>180,'files'=>['file.php'=>hash('sha256','fixture')]];
    $signature=['algorithm'=>'Ed25519','key_id'=>'fixture','signature'=>base64_encode(sodium_crypto_sign_detached(release_manifest_message($manifest),$secret))];
    $sigJson=json_encode($signature);$manifest['files']['update-manifest.sig']=hash('sha256',$sigJson);
    $zip=new ZipArchive();signature_check($zip->open($path,ZipArchive::OVERWRITE)===true,'ZIP create failed');$zip->addFromString('mininote-app/update-manifest.json',json_encode($manifest));$zip->addFromString('mininote-app/update-manifest.sig',$sigJson);$zip->close();
    $zip->open($path);release_verify_signature($zip,$config,'mininote-app/');$zip->close();
    foreach(['version','files','unsigned','unknown'] as $attack){$m=$manifest;$sig=$signature;if($attack==='version')$m['version']='9.9.9';if($attack==='files')$m['files']['file.php']=str_repeat('0',64);if($attack==='unknown')$sig['key_id']='attacker';$zip->open($path);$zip->addFromString('mininote-app/update-manifest.json',json_encode($m));if($attack==='unsigned')$zip->deleteName('mininote-app/update-manifest.sig');else $zip->addFromString('mininote-app/update-manifest.sig',json_encode($sig));$zip->close();$zip->open($path);$failed=false;try{release_verify_signature($zip,$config,'mininote-app/');}catch(Throwable $e){$failed=true;}$zip->close();signature_check($failed,'Tampered '.$attack.' signature accepted');}
    echo "Release signatures passed: valid trusted signer, changed version/hash, unsigned and unknown signer rejection\n";
}finally{@unlink($path);}

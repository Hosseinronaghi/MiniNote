<?php
function release_trusted_keys(array $config): array {
    $keys=$config['update_trusted_keys']??json_decode((string)@file_get_contents(dirname(__DIR__).'/release-public-keys.json'),true);
    if(!is_array($keys)||!$keys)throw new InvalidArgumentException('کلید معتبر ناشر برای بروزرسانی تنظیم نشده است.');return $keys;
}
function release_manifest_message(array $manifest): string {
    unset($manifest['files']['update-manifest.sig']);
    $sort=function($value)use(&$sort){if(!is_array($value))return $value;$list=$value===[]||array_keys($value)===range(0,count($value)-1);if(!$list)ksort($value,SORT_STRING);foreach($value as $key=>$item)$value[$key]=$sort($item);return $value;};
    return "MiniNote Update Manifest v1\n".json_encode($sort($manifest),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_LINE_TERMINATORS|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
}
function release_verify_signature(ZipArchive $zip,array $config,string $prefix): void {
    if(!function_exists('sodium_crypto_sign_verify_detached'))throw new InvalidArgumentException('تأیید امضای بروزرسانی به افزونهٔ Sodium نیاز دارد.');
    foreach(['update-manifest.json'=>2097152,'update-manifest.sig'=>8192] as $name=>$max){$stat=$zip->statName($prefix.$name);if(!$stat||(int)$stat['size']>$max)throw new InvalidArgumentException('Manifest یا امضای بسته موجود یا معتبر نیست.');}
    $raw=$zip->getFromName($prefix.'update-manifest.json');$signature=json_decode((string)$zip->getFromName($prefix.'update-manifest.sig'),true);$keys=release_trusted_keys($config);
    $keyId=is_array($signature)?($signature['key_id']??''):'';$key=is_string($keyId)?($keys[$keyId]??null):null;
    if(($signature['algorithm']??'')!=='Ed25519'||!is_string($key)||!is_string($signature['signature']??null))throw new InvalidArgumentException('امضای ناشر شناخته‌شده نیست.');
    $public=base64_decode($key,true);$sig=base64_decode($signature['signature'],true);
    if(!is_string($raw)||$public===false||strlen($public)!==32||$sig===false||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,release_manifest_message(json_decode($raw,true,64,JSON_THROW_ON_ERROR)),$public))throw new InvalidArgumentException('امضای بسته معتبر نیست؛ نصب متوقف شد.');
}

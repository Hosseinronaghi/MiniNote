<?php
function mininote_ip_in_cidr(string $ip,string $cidr): bool
{
    $parts=explode('/',$cidr,2);$addr=@inet_pton($ip);$network=@inet_pton(trim($parts[0]));
    if($addr===false||$network===false||strlen($addr)!==strlen($network))return false;
    if(isset($parts[1])&&!preg_match('/\A[0-9]+\z/',$parts[1]))return false;
    $bits=isset($parts[1])?(int)$parts[1]:strlen($addr)*8;
    if($bits<0||$bits>strlen($addr)*8)return false;
    $bytes=intdiv($bits,8);$remain=$bits%8;
    return substr($addr,0,$bytes)===substr($network,0,$bytes)&&(!$remain||((ord($addr[$bytes])^ord($network[$bytes]))&(255<<(8-$remain)))===0);
}
function mininote_trusted_proxy(array $config,string $ip): bool
{
    if(empty($config['trust_proxy_headers']))return false;
    $trusted=$config['trusted_proxies']??[];if(is_string($trusted))$trusted=explode(',',$trusted);
    foreach((array)$trusted as $cidr)if(mininote_ip_in_cidr($ip,trim((string)$cidr)))return true;
    return false;
}
function mininote_client_ip(array $config): string
{
    $remote=(string)($_SERVER['REMOTE_ADDR']??'unknown');
    if(!mininote_trusted_proxy($config,$remote))return $remote;
    $raw=(string)($_SERVER['HTTP_X_FORWARDED_FOR']??'');
    if(strlen($raw)>2048)return $remote;
    $hops=array_map('trim',explode(',',$raw));if(count($hops)>32)return $remote;
    foreach($hops as $hop)if(!filter_var($hop,FILTER_VALIDATE_IP))return $remote;
    $current=$remote;
    for($i=count($hops)-1;$i>=0&&mininote_trusted_proxy($config,$current);$i--)$current=$hops[$i];
    return $current;
}

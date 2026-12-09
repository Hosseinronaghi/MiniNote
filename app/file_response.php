<?php
/** Open under the runtime lock; the open handle remains valid if a restore renames the file. */
function mininote_send_file(string $path,string $name,string $mime,bool $inline): void
{
    $file=@fopen($path,'rb');$stat=$file?fstat($file):false;
    if(!$stat){if($file)fclose($file);http_response_code(404);exit('فایل موجود نیست.');}
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(isset($GLOBALS['mininote_runtime_lock']))flock($GLOBALS['mininote_runtime_lock'],LOCK_UN);
    $size=(int)$stat['size'];$start=0;$end=$size-1;
    header('Cache-Control: private, no-store');header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    $inline=$inline&&safe_inline_mime($mime)&&!preg_match('/[\r\n]/',$mime);
    header('Content-Type: '.($inline?$mime:'application/octet-stream'));
    header("Content-Disposition: ".($inline?'inline':'attachment')."; filename*=UTF-8''".rawurlencode(safe_filename($name)));
    if(!$inline)header("Content-Security-Policy: sandbox; default-src 'none'");
    $range=$_SERVER['HTTP_RANGE']??'';
    if($range!==''&&!isset($_SERVER['HTTP_IF_RANGE'])){
        if(!preg_match('/\Abytes=(\d{0,19})-(\d{0,19})\z/D',$range,$m)||($m[1]===''&&$m[2]==='')||$size===0){
            http_response_code(416);header("Content-Range: bytes */$size");fclose($file);exit;
        }
        if($m[1]==='')$start=max(0,$size-(int)$m[2]);
        else{$start=(int)$m[1];if($m[2]!=='')$end=min($end,(int)$m[2]);}
        if($start>$end||$start>=$size){http_response_code(416);header("Content-Range: bytes */$size");fclose($file);exit;}
        http_response_code(206);header("Content-Range: bytes $start-$end/$size");
    }
    $left=max(0,$end-$start+1);header('Content-Length: '.$left);
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD'){
        if($start>0)fseek($file,$start);
        while($left>0&&!connection_aborted()){ $bytes=fread($file,min(262144,$left));if($bytes===false||$bytes==='')break;echo $bytes;$left-=strlen($bytes); }
    }
    fclose($file);exit;
}

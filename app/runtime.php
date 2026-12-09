<?php
// Every application request holds a shared lock. Backup/restore/update acquire
// an exclusive lock without waiting, so a busy deployment fails safely.
function mininote_runtime_enter(array $config): void
{
    ensure_private_dir((string)$config['data_path']);
    $path=rtrim((string)$config['data_path'],'/\\').'/.runtime.lock';
    $handle=@fopen($path,'c');
    if(!$handle||!flock($handle,LOCK_SH|LOCK_NB)){http_response_code(503);header('Retry-After: 3');exit('عملیات نگهداری در حال اجراست؛ چند لحظه بعد دوباره تلاش کن.');}
    @chmod($path,0600);$GLOBALS['mininote_runtime_lock']=$handle;$GLOBALS['mininote_runtime_mode']=LOCK_SH;
    if(is_file(mininote_restore_journal_path($config))){
        if(!flock($handle,LOCK_EX|LOCK_NB)){http_response_code(503);header('Retry-After: 3');exit('بازیابی در حال تکمیل است.');}
        $GLOBALS['mininote_runtime_mode']=LOCK_EX;
        try{mininote_restore_recover($config);}catch(Throwable $e){error_log('MiniNote restore recovery blocked: '.$e->getMessage());http_response_code(503);exit('تکمیل بازیابی به بررسی مدیر نیاز دارد؛ داده‌های نگهداری‌شده را حذف نکن.');}
        flock($handle,LOCK_SH);$GLOBALS['mininote_runtime_mode']=LOCK_SH;
    }
}
function mininote_runtime_exclusive(array $config): int
{
    if(empty($GLOBALS['mininote_runtime_lock']))mininote_runtime_enter($config);
    $previous=(int)$GLOBALS['mininote_runtime_mode'];
    if($previous!==LOCK_EX&&!flock($GLOBALS['mininote_runtime_lock'],LOCK_EX|LOCK_NB)){
        flock($GLOBALS['mininote_runtime_lock'],LOCK_SH);
        throw new RuntimeException('درخواست دیگری فعال است؛ عملیات را پس از پایان آن دوباره اجرا کن.');
    }
    $GLOBALS['mininote_runtime_mode']=LOCK_EX;return $previous;
}
function mininote_runtime_release(int $previous): void
{
    if($previous===LOCK_SH&&isset($GLOBALS['mininote_runtime_lock'])){flock($GLOBALS['mininote_runtime_lock'],LOCK_SH);$GLOBALS['mininote_runtime_mode']=LOCK_SH;}
}
function mininote_restore_journal_path(array $config): string{return rtrim((string)$config['data_path'],'/\\').'/.restore-state.json';}
function mininote_restore_targets(array $config): array
{
    return ['uploads'=>rtrim((string)$config['upload_path'],'/\\'),'public'=>rtrim((string)$config['public_file_path'],'/\\'),'plugins'=>rtrim((string)$config['plugin_path'],'/\\')];
}
function mininote_remove_path(string $path): void
{
    if(is_link($path)||is_file($path)){if(!@unlink($path))throw new RuntimeException('حذف فایل موقت بازیابی ناموفق بود.');return;}
    if(!is_dir($path))return;
    foreach(new DirectoryIterator($path) as $item){if($item->isDot())continue;mininote_remove_path($item->getPathname());}
    if(!@rmdir($path))throw new RuntimeException('حذف پوشه موقت بازیابی ناموفق بود.');
}
function mininote_restore_journal(array $config,array $journal): void
{
    $path=mininote_restore_journal_path($config);$tmp=$path.'.writing';
    $json=json_encode($journal,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json))throw new RuntimeException('ثبت وضعیت بازیابی ممکن نیست.');
    @chmod($tmp,0600);if(!@rename($tmp,$path))throw new RuntimeException('انتشار وضعیت بازیابی ممکن نیست.');
}
function mininote_restore_recover(array $config,?PDO $db=null): bool
{
    $path=mininote_restore_journal_path($config);if(!is_file($path))return false;
    $state=json_decode((string)file_get_contents($path),true);
    if(!is_array($state)||!preg_match('/\A[a-f0-9]{24}\z/',(string)($state['token']??'')))throw new RuntimeException('ثبت وضعیت بازیابی معتبر نیست.');
    $targets=mininote_restore_targets($config);if(($state['targets']??null)!==$targets)throw new RuntimeException('مسیرهای تنظیمات پس از شروع بازیابی تغییر کرده‌اند.');
    $connection=$db??new PDO('sqlite:'.$config['db_path'],null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $q=$connection->prepare("SELECT meta_value FROM app_meta WHERE meta_key='restore_commit_token'");$q->execute();$committed=hash_equals($state['token'],(string)$q->fetchColumn());$q=null;
    foreach($targets as $key=>$live){
        $old=$live.'.restore-old-'.$state['token'];$new=$live.'.restore-new-'.$state['token'];
        if(!$committed){
            if(is_dir($old)){
                mininote_remove_path($live);
                if(!@rename($old,$live))throw new RuntimeException('بازگرداندن پوشه قبلی ناموفق بود.');
            }elseif(empty($state['had_live'][$key])&&!file_exists($new)){
                // Only a newly installed path with no original may be removed.
                mininote_remove_path($live);
            }
        }else mininote_remove_path($old);
        mininote_remove_path($new);
    }
    if(!@unlink($path))throw new RuntimeException('پاک‌سازی وضعیت بازیابی ناموفق بود.');
    return $committed;
}

function mininote_upgrade_state_path(array $config): string {
    return rtrim((string)$config['data_path'],'/\\').'/.upgrade-state.json';
}
function mininote_upgrade_record(array $config,array $state): void {
    $file=mininote_upgrade_state_path($config);$tmp=$file.'.pending';
    $json=json_encode($state,JSON_THROW_ON_ERROR);
    if(file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)||!chmod($tmp,0600)||!rename($tmp,$file))throw new RuntimeException('ثبت وضعیت بروزرسانی ناموفق بود.');
}
function mininote_upgrade_rollback(array $config,array $state): void {
    [$ok]=advanced_restore_code_rollback_locked($config,(string)$state['rollback']);
    if(!$ok)throw new RuntimeException('بازگردانی کد بروزرسانی ناموفق بود.');
    @unlink((string)$config['data_path'].'/upgrade.lock');
    if(!unlink(mininote_upgrade_state_path($config)))throw new RuntimeException('پاک‌سازی وضعیت بروزرسانی ناموفق بود.');
}

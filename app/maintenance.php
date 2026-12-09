<?php
function maintenance_options(PDO $db): array {
    return ['hours'=>max(1,min(720,(int)advanced_meta_get($db,'backup_interval_hours','24'))),'keep'=>max(2,min(100,(int)advanced_meta_get($db,'backup_keep_count','10')))];
}
function maintenance_backup(PDO $db,array $config,bool $force=false): array {
    $lock=@fopen(rtrim($config['data_path'],'/\\').'/.maintenance.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);return ['ok'=>false,'message'=>'اجرای دیگری از نگهداری فعال است.'];}
    @chmod(rtrim($config['data_path'],'/\\').'/.maintenance.lock',0600);
    try{
        $options=maintenance_options($db);$files=professional_backup_files($config);$latest=$files[0]['mtime']??0;if(!$force&&$latest>time()-$options['hours']*3600)return ['ok'=>true,'skipped'=>true,'message'=>'هنوز زمان پشتیبان بعدی نرسیده است.'];
        [$ok,$name]=professional_create_backup($db,$config);
        if(!$ok){$db->prepare('INSERT INTO app_meta VALUES(?,?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value')->execute(['backup_last_failure',now()]);return ['ok'=>false,'message'=>'ساخت پشتیبان انجام نشد؛ فضای ذخیره و درخواست‌های همزمان را بررسی کن.'];}
        $files=professional_backup_files($config);usort($files,fn($a,$b)=>($a['name']===$name?-1:($b['name']===$name?1:($b['mtime']<=>$a['mtime']))));$removed=0;foreach(array_slice($files,$options['keep']) as $file)if(professional_delete_backup($config,$file['name']))$removed++;
        $db->prepare('INSERT INTO app_meta VALUES(?,?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value')->execute(['backup_last_success',now()]);
        return ['ok'=>true,'name'=>$name,'removed'=>$removed,'message'=>'پشتیبان ساخته و سیاست نگهداری اجرا شد.'];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function maintenance_post(PDO $db,int $uid,array $config,string $action): void {
    if(!in_array($action,['save_backup_policy','run_scheduled_backup','check_tmdb_connection'],true))return;
    if(!user_is_admin($db,$uid)){flash('دسترسی مدیر لازم است.','error');redirect(url('settings'));}
    if($action==='save_backup_policy'){
        $hours=filter_var($_POST['hours']??0,FILTER_VALIDATE_INT);$keep=filter_var($_POST['keep']??0,FILTER_VALIDATE_INT);if($hours===false||$hours<1||$hours>720||$keep===false||$keep<2||$keep>100){flash('بازهٔ پشتیبان و تعداد نگهداری معتبر نیست.','error');redirect(url('settings',['tab'=>'data']));}
        db_begin_write_transaction($db);try{foreach(['backup_interval_hours'=>$hours,'backup_keep_count'=>$keep] as $k=>$v)$db->prepare('INSERT INTO app_meta VALUES(?,?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value')->execute([$k,(string)$v]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}flash('سیاست ذخیره شد؛ اجرای زمان‌بندی به Cron هاست نیاز دارد.');redirect(url('settings',['tab'=>'data']));
    }
    if($action==='run_scheduled_backup'){$result=maintenance_backup($db,$config,true);flash($result['message'],$result['ok']?'success':'error');redirect(url('settings',['tab'=>'data']));}
    try{favorite_tmdb_request($config,'/movie/603',['language'=>'fa-IR']);$msg='اتصال زندهٔ TMDB و اعتبار توکن تأیید شد.';$ok=true;}catch(Throwable $e){$msg=$e instanceof InvalidArgumentException?$e->getMessage():'اتصال سرویس اطلاعات برقرار نشد.';$ok=false;}
    flash($msg,$ok?'success':'error');redirect(url('settings',['tab'=>'system']));
}
function render_backup_policy(PDO $db,array $config): void {
    $options=maintenance_options($db);$files=professional_backup_files($config);$last=$files[0]??null;
    echo '<section class="panel"><h2>زمان‌بندی و نگهداری پشتیبان</h2><p>آخرین پشتیبان موجود: '.($last?e(fa_date(date('Y-m-d H:i:s',$last['mtime']))):'هنوز ساخته نشده').'</p><form method="post" class="field-grid">'.csrf_field().'<input type="hidden" name="action" value="save_backup_policy"><label>بازهٔ پشتیبان (ساعت)<input type="number" name="hours" min="1" max="720" value="'.$options['hours'].'"></label><label>تعداد نسخه‌های نگهداری‌شده<input type="number" name="keep" min="2" max="100" value="'.$options['keep'].'"></label><button class="btn">ذخیره سیاست</button></form><p class="muted">برای اجرای خودکار، Cron ساعتی هاست باید maintenance-cli.php scheduled را اجرا کند. این صفحه به‌تنهایی Cron ایجاد نمی‌کند.</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="run_scheduled_backup"><button class="btn primary">پشتیبان اکنون و اجرای نگهداری</button></form></section>';
}
function render_tmdb_diagnostics(): void {
    echo '<section class="panel"><h2>آزمون اتصال اطلاعات فیلم</h2><p class="muted">توکن روی سرور بررسی می‌شود و در صفحه نمایش داده نمی‌شود.</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="check_tmdb_connection"><button class="btn">بررسی اتصال زندهٔ TMDB</button></form></section>';
}

<?php
/** MiniNote v1.6.0 — tabbed settings renderer. Loaded only on the settings page. */

function settings_tab_url(string $tab): string
{
    return url('settings', ['tab'=>$tab]);
}

function render_settings_tabs(string $active, bool $isAdmin): void
{
    $tabs = [
        'account'=>['حساب','◎'],
        'appearance'=>['ظاهر','◐'],
        'modules'=>['بخش‌ها','▦'],
        'data'=>['داده و پشتیبان','⇩'],
        'access'=>['کاربران و دسترسی','♙'],
        'update'=>['بروزرسانی','↻'],
        'system'=>['امنیت و سیستم','⌁'],
        'logs'=>['لاگ‌ها و خطاها','≡'],
    ];
    echo '<nav class="settings-tabs" aria-label="بخش‌های تنظیمات">';
    foreach ($tabs as $key=>$meta) {
        if (in_array($key,['modules','access','update','system','logs'],true) && !$isAdmin) continue;
        echo '<a class="settings-tab '.($active===$key?'active':'').'" href="'.e(settings_tab_url($key)).'"><span>'.$meta[1].'</span><b>'.$meta[0].'</b></a>';
    }
    echo '</nav>';
}

function render_settings_page(PDO $db,int $uid,array $config): void
{
    $isAdmin=user_is_admin($db,$uid);
    $allowed=['account','appearance','modules','data','access','update','system','logs'];
    $tab=(string)($_GET['tab']??'account');
    if(!in_array($tab,$allowed,true) || (in_array($tab,['modules','access','update','system','logs'],true)&&!$isAdmin))$tab='account';

    echo '<div class="page-head compact"><div><p class="eyebrow">Settings</p><h1>تنظیمات</h1><p class="muted">تنظیمات به بخش‌های جدا تقسیم شده‌اند تا صفحه سبک‌تر و مدیریت آن ساده‌تر باشد.</p></div></div>';
    render_settings_tabs($tab,$isAdmin);
    echo '<div class="settings-tab-panel">';

    if($tab==='account'){
        $stmt=$db->prepare('SELECT username,display_name,created_at,last_login_at FROM users WHERE id=?');$stmt->execute([$uid]);$u=$stmt->fetch();
        echo '<div class="settings-grid"><section class="panel"><h2>مشخصات حساب</h2><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="save_profile"><label>نام نمایشی<input name="display_name" value="'.e($u['display_name']).'" required></label><label>نام کاربری<input name="username" value="'.e($u['username']).'" required minlength="3" autocomplete="username"></label><button class="btn primary">ذخیره مشخصات</button></form><div class="account-meta"><span>ساخته شده</span><b>'.e(fa_date($u['created_at'])).'</b><span>آخرین ورود</span><b>'.e(fa_date($u['last_login_at'])).'</b></div></section>';
        echo '<section class="panel"><h2>تغییر رمز عبور</h2><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="change_password"><label>رمز فعلی<input type="password" name="current_password" autocomplete="current-password" required></label><label>رمز جدید<input type="password" name="new_password" minlength="8" autocomplete="new-password" required></label><label>تکرار رمز جدید<input type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></label><button class="btn primary">تغییر رمز</button></form><div class="security-note">برای استفاده اینترنتی، برنامه را حتماً پشت HTTPS اجرا کن.</div></section></div>';
    }

    elseif($tab==='appearance'){
        echo '<section class="panel palette-settings wide"><div class="section-head"><div><p class="eyebrow">Appearance</p><h2>قالب‌های رنگی</h2></div></div><p class="muted">روشن و تیره مستقل‌اند؛ پالت فقط رنگ اصلی رابط را تغییر می‌دهد.</p><div class="palette-grid"><button type="button" data-palette-choice="indigo"><i class="swatch indigo"></i><b>ایندیگو</b></button><button type="button" data-palette-choice="ocean"><i class="swatch ocean"></i><b>اقیانوسی</b></button><button type="button" data-palette-choice="forest"><i class="swatch forest"></i><b>زمردی</b></button><button type="button" data-palette-choice="rose"><i class="swatch rose"></i><b>رز</b></button><button type="button" data-palette-choice="amber"><i class="swatch amber"></i><b>کهربایی</b></button></div></section>';
    }

    elseif($tab==='modules'){
        echo '<section class="panel wide module-settings-card"><div class="section-head"><div><p class="eyebrow">Workspace Modules</p><h2>مدیریت بخش‌ها</h2><p class="muted">فعال/غیرفعال‌کردن بخش‌ها، تغییر عنوان و ترتیب منو، دسترسی نقش‌ها و ساخت بخش سفارشی بدون کدنویسی.</p></div><a class="btn primary" href="'.url('modules').'">مدیریت بخش‌ها ←</a></div></section>';
        echo '<section class="panel wide"><h2>رفتار غیرفعال‌سازی</h2><p class="muted">غیرفعال‌کردن یک ماژول داده‌های آن را حذف نمی‌کند؛ فقط منو و دسترسی مربوط به آن بخش بسته می‌شود. بخش‌های حیاتی حساب و تنظیمات قابل خاموش‌کردن نیستند.</p></section>';
    }

    elseif($tab==='data'){
        if($isAdmin){
        $storage=storage_status($config);$storageClass=($storage['outside_webroot']&&$storage['writable'])?'secure':'warning';$storageLabel=$storage['outside_webroot']?'خارج از public_html':'داخل Web Root';
        echo '<section class="panel storage-panel wide"><div class="section-head"><div><p class="eyebrow">Private Storage</p><h2>فضای امن برنامه</h2></div><span class="storage-pill '.$storageClass.'">'.e($storageLabel).'</span></div><div class="storage-paths"><div><span>مسیر داده‌ها</span><code>'.e($storage['data_path']).'</code></div><div><span>دیتابیس</span><code>'.e($storage['db_path']).'</code></div><div><span>فایل‌های پروژه</span><code>'.e($storage['upload_path']).'</code></div></div><div class="security-note '.(!$storage['outside_webroot']?'warn':'').'">'.($storage['outside_webroot']?'✓ مسیر داده‌ها از طریق URL عمومی قابل دسترسی نیست.':'⚠ مسیر داده‌ها داخل Web Root تشخیص داده شده است.').'</div></section>';
        render_backup_policy($db,$config);
        $backups=professional_backup_files($config);
        echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Backup & Restore</p><h2>پشتیبان‌گیری امن</h2></div><form method="post">'.csrf_field().'<input type="hidden" name="action" value="create_backup"><button class="btn primary">＋ ساخت Backup</button></form></div><div class="backup-list">';
        if(!$backups)echo '<div class="empty small">هنوز Backup ساخته نشده.</div>';
        foreach(array_slice($backups,0,10) as$b)echo '<div class="backup-row"><div><b>'.e($b['name']).'</b><small>'.e(format_bytes($b['size'])).' · '.e(fa_digits(date('Y/m/d H:i',$b['mtime']))).'</small></div><div class="file-actions"><a class="btn mini ghost" href="backup.php?name='.rawurlencode($b['name']).'">⇩ دانلود</a><form method="post" data-confirm="این Backup بازگردانی شود؟ داده‌های فعلی جایگزین می‌شوند.">'.csrf_field().'<input type="hidden" name="action" value="restore_backup"><input type="hidden" name="backup_name" value="'.e($b['name']).'"><button class="btn mini">بازگردانی</button></form><form method="post" data-confirm="این Backup حذف شود؟">'.csrf_field().'<input type="hidden" name="action" value="delete_backup"><input type="hidden" name="backup_name" value="'.e($b['name']).'"><button class="btn mini danger">حذف</button></form></div></div>';
        echo '</div></section>';
        }
        $versionsQ=$db->prepare('SELECT * FROM entity_versions WHERE user_id=? ORDER BY id DESC LIMIT 100');$versionsQ->execute([$uid]);$versions=array_slice(array_values(array_filter($versionsQ->fetchAll(),static function(array $row)use($db,$uid):bool{$module=module_key_for_entity_type((string)$row['entity_type']);return $module!==null&&module_user_can($db,$uid,$module,'view');})),0,20);
        echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Version History</p><h2>تاریخچه نسخه‌ها</h2><p class="muted">بازگردانی از این بخش فقط مشخصات اصلی مورد را برمی‌گرداند؛ زیرآیتم‌ها دست‌نخورده می‌مانند.</p></div><span class="badge">'.fa_digits(count($versions)).'</span></div><div class="version-list">';
        if(!$versions)echo '<div class="empty small">هنوز Snapshotی ثبت نشده.</div>';
        foreach($versions as$v){$labels=['note'=>'یادداشت','project'=>'پروژه','checklist'=>'چک‌لیست','template'=>'قالب','link'=>'پیوند'];$module=module_key_for_entity_type((string)$v['entity_type']);echo '<div class="version-row"><div><b>'.e($v['title']?:'بدون عنوان').'</b><small>'.e($labels[$v['entity_type']]??$v['entity_type']).' · '.e(fa_digits(fa_date($v['created_at']))).'</small></div>';if($module!==null&&module_user_can($db,$uid,$module,'edit'))echo '<form method="post" data-confirm="مشخصات اصلی نسخه انتخاب‌شده جایگزین مشخصات فعلی شود؟ زیرآیتم‌ها تغییر نمی‌کنند.">'.csrf_field().'<input type="hidden" name="action" value="restore_entity_version"><input type="hidden" name="version_id" value="'.(int)$v['id'].'"><button class="btn mini ghost">بازگردانی مشخصات</button></form>';echo '</div>';}
        echo '</div></section>';
    }


    elseif($tab==='access'){
        $roles=$db->query('SELECT * FROM roles ORDER BY is_system DESC,title')->fetchAll();
        echo '<section class="panel wide"><div class="section-head"><div><p class="eyebrow">Roles & Permissions</p><h2>نقش‌ها و دسترسی ماژول‌ها</h2><p class="muted">دسترسی نقش کاربر قابل تنظیم است؛ نقش مدیر همیشه دسترسی کامل دارد.</p></div><a class="btn ghost" href="'.url('users').'">کاربران ←</a></div>';
        foreach($roles as$r){$adminRole=(string)$r['role_key']==='admin';echo '<'.($adminRole?'div':'form').($adminRole?'':' method="post"').' class="role-permission-block">';if(!$adminRole)echo csrf_field().'<input type="hidden" name="action" value="save_role_permissions"><input type="hidden" name="role_id" value="'.(int)$r['id'].'">';echo '<h3>'.e($r['title']).($adminRole?' <span class="badge">دسترسی کامل ثابت</span>':'').'</h3><div class="permission-table"><div class="permission-head"><b>بخش</b><span>دیدن</span><span>ساخت</span><span>ویرایش</span><span>حذف</span><span>انتشار</span></div>';foreach(module_builtin_definitions() as$key=>$def){$q=$db->prepare('SELECT * FROM role_module_permissions WHERE role_id=? AND module_key=?');$q->execute([(int)$r['id'],$key]);$p=$adminRole?['can_view'=>1,'can_create'=>1,'can_edit'=>1,'can_delete'=>1,'can_publish'=>1]:($q->fetch()?:['can_view'=>1,'can_create'=>1,'can_edit'=>1,'can_delete'=>0,'can_publish'=>0]);echo '<div class="permission-row"><b>'.e($def['title']).'</b>';foreach(['can_view','can_create','can_edit','can_delete','can_publish'] as$c)echo '<label><input type="checkbox" name="perm['.e($key).']['.$c.']" value="1" '.(!empty($p[$c])?'checked':'').($adminRole?' disabled':'').'></label>';echo '</div>';}echo '</div>';if(!$adminRole)echo '<button class="btn primary">ذخیره دسترسی‌ها</button>';echo '</'.($adminRole?'div':'form').'>';}
        echo '</section>';
    }

    elseif($tab==='update'){
        $hist=$db->query('SELECT * FROM update_history ORDER BY id DESC LIMIT 15')->fetchAll();
        echo '<section class="panel wide updater-panel"><div class="section-head"><div><p class="eyebrow">Safe Updater</p><h2>بروزرسانی سیستم</h2><p class="muted">نسخه فعلی: <b>'.e(advanced_current_version()).'</b>. قبل از نصب، Backup داده و Snapshot کد برای Rollback ساخته می‌شود.</p></div></div><form method="post" enctype="multipart/form-data" class="stack">'.csrf_field().'<input type="hidden" name="action" value="install_update_zip"><label>فایل ZIP بروزرسانی<input type="file" name="update_zip" accept=".zip" required></label><div class="security-note">بسته باید update-manifest.json معتبر داشته باشد. دیتابیس، config.php، storage و فایل‌های خصوصی هرگز از ZIP جایگزین نمی‌شوند.</div><button class="btn primary" data-confirm="قبل از بروزرسانی Backup ساخته می‌شود. ادامه؟">بررسی و نصب بروزرسانی</button></form></section>';
        echo '<section class="panel wide"><div class="section-head"><h2>افزونه‌ها</h2><a class="btn ghost" href="'.url('plugins').'">مدیریت افزونه‌ها ←</a></div><p class="muted">Plugin ZIP مستقل از بروزرسانی هسته نصب می‌شود و پس از نصب پیش‌فرض غیرفعال است.</p></section>';
        $repo=advanced_meta_get($db,'github_repo','');$latest=$_SESSION['mininote_latest_release']??null;echo '<section class="panel wide"><h2>بررسی نسخه از GitHub</h2><form method="post" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="check_github_update"><label>Repository عمومی<input name="github_repo" value="'.e($repo).'" placeholder="owner/repository"></label><button class="btn ghost">بررسی آخرین Release</button></form>';if(is_array($latest)){echo '<div class="github-release-card"><b>'.e($latest['name']?:$latest['tag']).'</b><small>'.e($latest['tag']).'</small><p>'.e(text_substr((string)$latest['body'],0,800)).'</p>';if(!empty($latest['asset_url']))echo '<form method="post" data-confirm="Release از GitHub دانلود و نصب شود؟">'.csrf_field().'<input type="hidden" name="action" value="install_github_update"><button class="btn primary">دانلود و نصب همین Release</button></form>';else echo '<div class="security-note warn">Asset نصب‌شدنی در Release پیدا نشد.</div>';echo '</div>';}echo '</section>';$rollbacks=advanced_code_rollback_files($config);echo '<section class="panel wide"><h2>Rollback کد</h2><p class="muted">Snapshotهای کد قبل از بروزرسانی؛ داده و دیتابیس دست‌نخورده می‌مانند.</p><div class="backup-list">';if(!$rollbacks)echo '<div class="empty small">Snapshotی وجود ندارد.</div>';foreach(array_slice($rollbacks,0,8) as$r)echo '<div class="backup-row"><div><b>'.e($r['name']).'</b><small>'.e(format_bytes($r['size'])).' · '.e(fa_digits(date('Y/m/d H:i',$r['mtime']))).'</small></div><form method="post" data-confirm="کد برنامه به این Snapshot برگردد؟">'.csrf_field().'<input type="hidden" name="action" value="rollback_code"><input type="hidden" name="rollback_name" value="'.e($r['name']).'"><button class="btn mini danger">Rollback</button></form></div>';echo '</div></section>';
        echo '<section class="panel wide"><h2>تاریخچه بروزرسانی</h2><div class="version-list">';if(!$hist)echo '<div class="empty small">هنوز بروزرسانی از پنل انجام نشده.</div>';foreach($hist as$h)echo '<div class="version-row"><div><b>'.e($h['from_version']).' → '.e($h['to_version']).'</b><small>'.e($h['status']).' · '.e(fa_date($h['created_at'])).'</small><p>'.e($h['message']).'</p></div></div>';echo '</div></section>';
    }

    elseif($tab==='logs'){
        $errors=mininote_recent_error_logs($config,300);
        $aq=$db->query('SELECT a.*,u.username,u.display_name,p.title project_title FROM activity_log a LEFT JOIN users u ON u.id=a.user_id LEFT JOIN projects p ON p.id=a.project_id ORDER BY a.id DESC LIMIT 300');
        $activities=$aq?$aq->fetchAll():[];
        echo '<section class="panel wide"><div class="section-head"><div><p class="eyebrow">Logs & Errors</p><h2>لاگ‌ها و خطاها</h2><p class="muted">خطاهای PHP و Runtime در فضای خصوصی خارج از public_html ذخیره می‌شوند. Request ID برای پیدا کردن خطای گزارش‌شده استفاده می‌شود.</p></div><form method="post" data-confirm="همه فایل‌های خطای MiniNote پاک شوند؟">'.csrf_field().'<input type="hidden" name="action" value="clear_error_logs"><button class="btn danger">پاک‌کردن لاگ خطا</button></form></div>';
        echo '<div class="log-summary"><span class="badge">خطاها: '.fa_digits(count($errors)).'</span><span class="badge">فعالیت‌ها: '.fa_digits(count($activities)).'</span><code>'.e((string)$config['log_path']).'</code></div></section>';
        echo '<section class="panel wide"><div class="section-head"><h2>خطاهای برنامه</h2><span class="badge">آخرین '.fa_digits(count($errors)).' مورد</span></div><div class="log-table">';
        if(!$errors)echo '<div class="empty small">خطایی ثبت نشده است.</div>';
        foreach($errors as$er){$ctx=is_array($er['context']??null)?$er['context']:[];$level=strtoupper((string)($er['level']??'LOG'));echo '<details class="log-row"><summary><span class="log-level level-'.e(strtolower($level)).'">'.e($level).'</span><b>'.e((string)($er['message']??'' )).'</b><small>'.e((string)($er['time']??'')).'</small></summary><div class="log-detail"><div><b>Request ID</b><code>'.e((string)($er['request_id']??'')).'</code></div><div><b>درخواست</b><code>'.e(trim((string)($er['method']??'').' '.(string)($er['uri']??''))).'</code></div><div><b>User ID</b><code>'.(int)($er['user_id']??0).'</code></div>'.(!empty($ctx['file'])?'<div><b>فایل</b><code>'.e((string)$ctx['file']).':'.(int)($ctx['line']??0).'</code></div>':'').(!empty($ctx['trace'])?'<pre>'.e((string)$ctx['trace']).'</pre>':'').'</div></details>';}
        echo '</div></section>';
        echo '<section class="panel wide"><div class="section-head"><h2>لاگ فعالیت کاربران</h2><span class="badge">آخرین '.fa_digits(count($activities)).' مورد</span></div><div class="log-table">';
        if(!$activities)echo '<div class="empty small">فعالیتی ثبت نشده است.</div>';
        foreach($activities as$a){$who=(string)($a['display_name']?:$a['username']?:('User #'.$a['user_id']));echo '<div class="activity-log-row"><span>'.e(fa_date((string)$a['created_at'])).'</span><b>'.e($who).'</b><code>'.e((string)$a['action']).'</code><span>'.e((string)$a['summary']).'</span>'.(!empty($a['project_title'])?'<small>'.e((string)$a['project_title']).'</small>':'').'</div>';}
        echo '</div></section>';
    }

    elseif($tab==='system'){
        $storage=storage_status($config);
        $checks=[['PHP',PHP_VERSION,version_compare(PHP_VERSION,'8.0','>=')],['SQLite',extension_loaded('pdo_sqlite')?'فعال':'غیرفعال',extension_loaded('pdo_sqlite')],['cURL',function_exists('curl_init')?'فعال':'غیرفعال',function_exists('curl_init')],['Storage',$storage['writable']?'قابل نوشتن':'غیرقابل نوشتن',(bool)$storage['writable']],['خارج از public_html',$storage['outside_webroot']?'بله':'خیر',(bool)$storage['outside_webroot']],['Rewrite','.htaccess موجود',is_file(__DIR__.'/../.htaccess')]];
        echo '<section class="panel wide system-health"><div class="section-head"><div><p class="eyebrow">Diagnostics</p><h2>وضعیت سیستم</h2></div></div><div class="health-check-grid">';foreach($checks as[$n,$v,$ok])echo '<div class="health-check '.($ok?'ok':'bad').'"><span>'.($ok?'✓':'!').'</span><div><b>'.e($n).'</b><small>'.e($v).'</small></div></div>';echo '</div><p class="muted mini-copy">upload_max_filesize='.e((string)ini_get('upload_max_filesize')).' · post_max_size='.e((string)ini_get('post_max_size')).' · memory_limit='.e((string)ini_get('memory_limit')).'</p></section>';
        echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Security Review</p><h2>بررسی امنیت انتشار</h2></div></div><div class="health-check-grid">';foreach(professional_security_checks($config) as[$n,$v,$ok])echo '<div class="health-check '.($ok?'ok':'bad').'"><span>'.($ok?'✓':'!').'</span><div><b>'.e($n).'</b><small>'.e($v).'</small></div></div>';echo '</div>';if(!mininote_request_is_https($config))echo '<div class="security-note warn">⚠ اتصال HTTPS تشخیص داده نشد. اگر برنامه پشت پروکسی با ترمینیشن TLS اجرا می‌شود، <code>MININOTE_TRUST_PROXY_HEADERS=true</code> یا <code>MININOTE_BASE_URL=https://...</code> را فعال کن؛ در غیر این صورت نشست‌ها و داده‌ها روی HTTP شنودپذیرند.</div>';echo '</section>';
    }

    if($tab==='system'&&$isAdmin)render_tmdb_diagnostics();
    echo '</div>';
}

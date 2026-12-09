<?php
function work_publish_schema(PDO $db): void {
    sqlite_add_column($db,'public_listings','private_override INTEGER NOT NULL DEFAULT 0');
    $db->exec("CREATE TABLE IF NOT EXISTS work_media (
      id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      file_id INTEGER REFERENCES user_files(id) ON DELETE RESTRICT, kind TEXT NOT NULL, source TEXT NOT NULL, locator TEXT NOT NULL DEFAULT '',
      title TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', transcript TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL, deleted_at TEXT
    );
    CREATE INDEX IF NOT EXISTS idx_work_media_owner ON work_media(user_id,deleted_at,id DESC);
    CREATE TABLE IF NOT EXISTS work_notes (
      note_id INTEGER NOT NULL REFERENCES notes(id) ON DELETE CASCADE,media_id INTEGER NOT NULL REFERENCES work_media(id) ON DELETE CASCADE,
      position INTEGER NOT NULL DEFAULT 0, PRIMARY KEY(note_id,media_id)
    );
    CREATE TABLE IF NOT EXISTS work_publications (
      id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
      kind TEXT NOT NULL,entity_id INTEGER NOT NULL,title TEXT NOT NULL,description TEXT NOT NULL DEFAULT '',status TEXT NOT NULL,
      slug TEXT NOT NULL,password_hash TEXT NOT NULL DEFAULT '',show_home INTEGER NOT NULL DEFAULT 0,allow_index INTEGER NOT NULL DEFAULT 0,
      allow_download INTEGER NOT NULL DEFAULT 0,cover_id INTEGER REFERENCES user_files(id) ON DELETE SET NULL,UNIQUE(kind,entity_id)
    );
    CREATE TABLE IF NOT EXISTS work_paths (
      slug TEXT COLLATE NOCASE PRIMARY KEY, publication_id INTEGER NOT NULL REFERENCES work_publications(id) ON DELETE CASCADE
    )");
}
function work_url(string $slug=''): string {
    global $config;
    if($slug!==''&&!empty($config['work_friendly_urls']))return app_base_url().'/'.rawurlencode($slug);
    return app_base_url().'/index.php?page=work-view'.($slug===''?'':'&work_slug='.rawurlencode($slug));
}
function work_media_row(PDO $db,int $id,int $uid): ?array {
    $q=$db->prepare('SELECT * FROM work_media WHERE id=? AND user_id=? AND deleted_at IS NULL');$q->execute([$id,$uid]);return $q->fetch()?:null;
}
function work_publication(PDO $db,string $kind,int $id): ?array {
    $q=$db->prepare('SELECT * FROM work_publications WHERE kind=? AND entity_id=?');$q->execute([$kind,$id]);return $q->fetch()?:null;
}
function work_publication_entity(PDO $db,array $p): ?array {
    $uid=(int)$p['user_id'];$kind=(string)$p['kind'];$id=(int)$p['entity_id'];
    $q=$db->prepare('SELECT is_active FROM users WHERE id=?');$q->execute([$uid]);if((int)$q->fetchColumn()!==1)return null;
    if($kind==='note')return module_public_enabled($db,'notes')?public_entity_row($db,'note',$id,$uid):null;
    if($kind==='media')return module_public_enabled($db,'files')?work_media_row($db,$id,$uid):null;
    return null;
}
function work_publication_allowed(array $p): bool {
    if(in_array($p['status'],['public','unlisted'],true))return true;
    if($p['status']!=='password')return false;
    $access=$_SESSION['work_publication_access'][$p['id']]??[];
    return ($access['until']??0)>time()&&hash_equals(hash('sha256',$p['password_hash']), (string)($access['hash']??''));
}
function work_provider(string $value): ?array {
    $u=parse_url($value);if(!$u||strtolower($u['scheme']??'')!=='https'||(isset($u['user'])||isset($u['pass']))||isset($u['port']))return null;
    $host=strtolower($u['host']??'');$path=$u['path']??'';$id='';
    if(in_array($host,['youtube.com','www.youtube.com','m.youtube.com','youtu.be'],true)){
        if($host==='youtu.be')$id=trim($path,'/');
        elseif(preg_match('~^/(?:shorts|embed|live)/([^/]+)/?$~D',$path,$m))$id=$m[1];
        elseif($path==='/watch'){parse_str($u['query']??'',$query);$id=is_string($query['v']??null)?$query['v']:'';}
        if(preg_match('/^[A-Za-z0-9_-]{11}$/D',$id))return ['youtube',$id];
    }
    if(in_array($host,['aparat.com','www.aparat.com'],true)&&preg_match('~^/v/([a-zA-Z0-9]{2,30})/?$~D',$path,$m))return ['aparat',$m[1]];
    if(in_array($host,['vimeo.com','www.vimeo.com','player.vimeo.com'],true)&&preg_match('~^/(?:video/)?([0-9]{1,14})/?$~D',$path,$m))return ['vimeo',$m[1]];
    return null;
}
function work_media_link(array $m,?array $p=null): string {
    return app_base_url().'/work-file.php?id='.(int)$m['id'].($p?'&publication='.(int)$p['id']:'');
}
function work_render_player(array $m,?array $p=null): string {
    $html='<figure class="work-player"><figcaption>'.e($m['title']).'</figcaption>';
    if(in_array($m['source'],['youtube','aparat','vimeo'],true)){
        [$src,$link]=match($m['source']){
            'youtube'=>['https://www.youtube-nocookie.com/embed/','https://www.youtube.com/watch?v='],
            'aparat'=>['https://www.aparat.com/video/video/embed/videohash/','https://www.aparat.com/v/'],
            'vimeo'=>['https://player.vimeo.com/video/','https://vimeo.com/'],
        };
        $src.=rawurlencode($m['locator']).($m['source']==='aparat'?'/vt/frame':'');$link.=rawurlencode($m['locator']);
        $html.='<button type="button" class="btn" data-work-embed="'.e($src).'" hidden>بارگذاری پخش‌کنندهٔ سرویس</button><a href="'.e($link).'" target="_blank" rel="noopener noreferrer">بازکردن منبع</a>';
    }else{
        $src=$m['source']==='file'?work_media_link($m,$p):normalize_http_url($m['locator']);
        if($m['source']==='link'||preg_match('~\.m3u8(?:[?#]|$)~i',$src)){
            $html.='<a href="'.e($src).'" target="_blank" rel="noopener noreferrer">بازکردن منبع</a>';
        }
        if($m['source']!=='link'){
            $tag=$m['kind']==='audio'?'audio':'video';$html.='<'.$tag.' controls playsinline preload="none" data-work-player="'.(int)$m['id'].'" src="'.e($src).'"></'.$tag.'><label class="work-speed">سرعت پخش <select data-work-speed><option value="0.75">۰٫۷۵</option><option value="1" selected>۱</option><option value="1.25">۱٫۲۵</option><option value="1.5">۱٫۵</option><option value="2">۲</option></select></label>';
        }
        if($m['source']==='file'&&(!$p||(int)$p['allow_download']))$html.='<a class="btn mini" href="'.e($src).'&amp;download=1">دانلود</a>';
    }
    if($m['description']!=='')$html.='<p>'.nl2br(e($m['description'])).'</p>';
    if($m['transcript']!=='')$html.='<details><summary>متن پیاده‌شده</summary><p>'.nl2br(e($m['transcript'])).'</p></details>';
    return $html.'</figure>';
}
function work_note_media(PDO $db,int $note,int $uid): array {
    $q=$db->prepare('SELECT m.* FROM work_notes n JOIN work_media m ON m.id=n.media_id WHERE n.note_id=? AND m.user_id=? AND m.deleted_at IS NULL ORDER BY n.position,m.id');$q->execute([$note,$uid]);return $q->fetchAll();
}
function work_public_view(PDO $db,array $config,string $slug): void {
    header('Cache-Control: private, no-store');
    if($slug===''){
        public_render_head('انتشارها',$config);public_render_header($config);
        echo '<main class="public-list-shell"><h1>انتشارها</h1><div class="card-grid">';
        $rows=$db->query("SELECT * FROM work_publications WHERE status='public' AND show_home=1 ORDER BY id DESC")->fetchAll();$shown=0;
        foreach($rows as $p){if(!work_publication_entity($db,$p))continue;
            echo '<a class="panel" href="'.e(work_url($p['slug'])).'"><h2>'.e($p['title']).'</h2><p>'.e($p['description']).'</p></a>';if(++$shown>=100)break;}
        echo '</div></main>';work_public_end();
    }
    $q=$db->prepare('SELECT p.* FROM work_paths w JOIN work_publications p ON p.id=w.publication_id WHERE w.slug=?');$q->execute([$slug]);$p=$q->fetch();
    $entity=$p&&$p['status']!=='private'?work_publication_entity($db,$p):null;
    if(!$entity){http_response_code(404);public_render_head('پیدا نشد',$config,true);echo '<main class="public-list-shell">صفحه پیدا نشد.</main>';work_public_end();}
    if(!work_publication_allowed($p)){
        public_render_head('انتشار رمزدار',$config,true);
        echo '<main class="public-list-shell"><form class="panel stack" method="post" action="'.e(app_base_url().'/work-action.php').'">'.csrf_field().'<input type="hidden" name="unlock" value="'.(int)$p['id'].'"><label>رمز انتشار<input type="password" name="password" required></label><button class="btn primary">باز کردن</button>';
        if($msg=take_flash())echo '<p role="status">'.e($msg['message']).'</p>';
        echo '</form></main>';work_public_end();
    }
    if($slug!==$p['slug']){header('Location: '.work_url($p['slug']),true,302);exit;}
    public_render_head($p['title'],$config,$p['status']!=='public'||!(int)$p['allow_index']);public_render_header($config);
    echo '<main class="public-item-shell"><article class="public-content-card"><h1>'.e($p['title']).'</h1><p>'.nl2br(e($p['description'])).'</p>';
    if(!empty($p['cover_id']))echo '<img class="work-cover" loading="lazy" decoding="async" alt="" src="'.e(app_base_url().'/work-file.php?cover=1&publication='.(int)$p['id']).'">';
    if($p['kind']==='note'){
        echo '<div class="public-note-body">'.note_body_html($entity['body']).'</div>';
        foreach(work_note_media($db,(int)$p['entity_id'],(int)$p['user_id']) as $m)echo work_render_player($m,$p);
    }else echo work_render_player($entity,$p);
    echo '</article></main>';work_public_end();
}
function work_public_end(): void {
    echo '<script defer src="'.e(app_base_url()).'/assets/js/work-publish.js?v=1.9.0"></script>';public_render_end();exit;
}

function work_slug_available(PDO $db,string $slug,string $kind,int $id): bool {
    if(preg_match('/^(project|note|checklist|link)-[0-9]+$/D',$slug)||in_array($slug,['api','admin','login','logout','dashboard','app','share','bookmark','files','file','links','notes','projects','assets','storage','action','public-action','download','go','index','setup','settings','archive','search','work','w','p','n','c','plugins','tools','tests'],true))return false;
    $q=$db->prepare("SELECT 1 FROM public_listings WHERE entity_type='project' AND public_slug=? COLLATE NOCASE");$q->execute([$slug]);if($q->fetchColumn())return false;
    $q=$db->prepare('SELECT p.kind,p.entity_id FROM work_paths w JOIN work_publications p ON p.id=w.publication_id WHERE w.slug=?');$q->execute([$slug]);$row=$q->fetch();
    return !$row||($row['kind']===$kind&&(int)$row['entity_id']===$id);
}
function work_form_start(string $op,string $kind='',int $id=0,string $options=''): string {
    return '<form method="post" action="work-action.php" '.$options.'>'.csrf_field().'<input type="hidden" name="op" value="'.e($op).'"><input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="id" value="'.$id.'">';
}
function work_publication_form(PDO $db,int $uid,string $kind,int $id,string $title): void {
    $module=$kind==='note'?'notes':'files';
    if(!module_user_can($db,$uid,$module,'publish')||!module_user_can($db,$uid,$module,'edit'))return;
    $p=work_publication($db,$kind,$id);
    echo '<details class="panel"><summary>انتشار و آدرس دلخواه</summary>'.work_form_start('publish',$kind,$id,'class="stack"');
    if($kind==='note')echo '<p>با ذخیرهٔ این تنظیمات، مسیرهای عمومی و اشتراک قدیمی این یادداشت غیرفعال می‌شوند. برای اشتراک، آدرس همین بخش را بفرستید.</p>';
    if($p&&$p['status']!=='private')echo '<p><a href="'.e(work_url($p['slug'])).'">'.e(work_url($p['slug'])).'</a></p>';
    echo '<label>عنوان انتشار<input required maxlength="200" name="title" value="'.e($p['title']??$title).'"></label><label>آدرس دلخواه<input required maxlength="90" name="slug" value="'.e($p['slug']??public_slugify($title)).'" placeholder="iraneman"></label><label>معرفی<textarea name="description" rows="3">'.e($p['description']??'').'</textarea></label><label>وضعیت<select name="status">';
    foreach(['private'=>'پیش‌نویس / خصوصی','public'=>'عمومی','unlisted'=>'فهرست‌نشده','password'=>'رمزدار'] as $k=>$label)echo '<option value="'.$k.'"'.(($p['status']??'private')===$k?' selected':'').'>'.$label.'</option>';
    echo '</select></label><label>رمز جدید (برای حالت رمزدار)<input name="password" type="password" maxlength="72" autocomplete="new-password"></label>';
    if(module_user_can($db,$uid,'files','view')){
        $q=$db->prepare("SELECT id,original_name FROM user_files WHERE user_id=? AND mime_type IN ('image/jpeg','image/png','image/webp','image/avif','image/gif') ORDER BY id DESC LIMIT 250");$q->execute([$uid]);
        echo '<label>تصویر جلد از فایل‌های من<select name="cover_id"><option value="0">بدون جلد</option>';
        foreach($q as $file)echo '<option value="'.(int)$file['id'].'"'.((int)($p['cover_id']??0)===(int)$file['id']?' selected':'').'>'.e($file['original_name']).'</option>';
        echo '</select></label>';
    }
    foreach(['show_home'=>'نمایش در ویترین انتشارها','allow_index'=>'اجازهٔ نمایه‌سازی در حالت عمومی','allow_download'=>'نمایش دکمهٔ دانلود فایل'] as $k=>$label)echo '<label class="check-line"><input type="checkbox" name="'.$k.'" value="1"'.(!empty($p[$k])?' checked':'').'>'.$label.'</label>';
    echo '<button class="btn primary">ذخیرهٔ انتشار</button></form></details>';
}
function work_render_library(PDO $db,int $uid,int $id): void {
    $m=$id?work_media_row($db,$id,$uid):null;$trash=isset($_GET['trash']);
    $canSave=module_user_can($db,$uid,'files',$id?'edit':'create');
    echo '<div class="page-head"><h1>صدا و ویدیو</h1><a class="btn" href="'.e(url('media-library',$trash?[]:['trash'=>1])).'">'.($trash?'کتابخانه':'سطل زباله').'</a><a class="btn" href="'.e(work_url()).'">ویترین انتشارها</a></div>';
    if($m){echo work_render_player($m);work_publication_form($db,$uid,'media',$id,$m['title']);}
    if(!$trash&&$canSave&&(!$id||$m)){
        echo '<details class="panel"'.($m?' open':'').'><summary>'.($m?'ویرایش رسانه':'افزودن رسانه').'</summary>'.work_form_start('save','media',$id,'class="stack" enctype="multipart/form-data"');
        echo '<label>عنوان<input name="title" maxlength="200" required value="'.e($m['title']??'').'"></label><label>نوع<select name="kind"><option value="audio">صوت</option><option value="video"'.(($m['kind']??'')==='video'?' selected':'').'>ویدیو</option></select></label><label>منبع<select name="source">'.($m?'<option value="keep">منبع فعلی</option>':'').'<option value="upload">آپلود</option><option value="existing">فایل موجود</option><option value="direct">لینک مستقیم</option><option value="provider">YouTube، آپارات یا Vimeo</option><option value="link">کارت پیوند</option></select></label><label>فایل جدید<input type="file" name="media_file" accept="audio/*,video/*"></label>';
        $q=$db->prepare("SELECT id,original_name FROM user_files WHERE user_id=? AND (mime_type LIKE 'video/%' OR mime_type LIKE 'audio/%') ORDER BY id DESC LIMIT 250");$q->execute([$uid]);
        echo '<label>فایل موجود<select name="file_id"><option value="">انتخاب کنید</option>';
        foreach($q as $file)echo '<option value="'.(int)$file['id'].'">'.e($file['original_name']).'</option>';
        echo '</select></label><p class="muted">برای فایل بزرگ، اول در «فایل‌های من» به‌صورت تکه‌ای بارگذاری کنید.</p><label>آدرس HTTPS<input type="url" name="locator"></label><label>توضیحات<textarea name="description">'.e($m['description']??'').'</textarea></label><label>متن پیاده‌شده<textarea name="transcript">'.e($m['transcript']??'').'</textarea></label><button class="btn primary">ذخیره</button></form></details>';
    }
    $q=$db->prepare('SELECT id,title,kind,source FROM work_media WHERE user_id=? AND deleted_at IS '.($trash?'NOT ':'').'NULL ORDER BY id DESC LIMIT 36 OFFSET ?');
    $page=min(100000,max(1,request_int('p')));$q->bindValue(1,$uid,PDO::PARAM_INT);$q->bindValue(2,($page-1)*36,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll();
    $allowed=module_user_can($db,$uid,'files',$trash?'create':'delete');
    if($allowed)echo work_form_start($trash?'restore':'trash','media',0,'class="panel" data-bulk-select data-confirm="عملیات روی رسانه‌های انتخاب‌شده انجام شود؟"').'<label><input type="checkbox" data-bulk-all> انتخاب همهٔ این صفحه</label> <output data-bulk-count></output> <button class="btn">'.($trash?'بازگردانی':'انتقال به سطل زباله').'</button>';
    foreach($rows as $item)echo '<div class="panel">'.($allowed?'<input type="checkbox" name="ids[]" value="'.(int)$item['id'].'" aria-label="'.e('انتخاب '.$item['title']).'"> ':'').($trash?e($item['title']):'<a href="'.e(url('media-library',['id'=>$item['id']])).'">'.e($item['title']).'</a>').'</div>';
    if($allowed)echo '</form>';
    if(!$rows)echo '<p class="empty">رسانه‌ای در این صفحه نیست.</p>';
    $extra=$trash?['trash'=>1]:[];
    if($page>1)echo '<a class="btn" href="'.e(url('media-library',$extra+['p'=>$page-1])).'">قبلی</a> ';
    if(count($rows)===36)echo '<a class="btn" href="'.e(url('media-library',$extra+['p'=>$page+1])).'">بعدی</a>';
}
function work_render_note_panel(PDO $db,int $uid,int $note,string $title): void {
    work_publication_form($db,$uid,'note',$note,$title);
    if(!module_user_can($db,$uid,'files','view'))return;
    $edit=module_user_can($db,$uid,'notes','edit');
    echo '<details class="panel"><summary>رسانه‌های کتابخانه</summary>';
    foreach(work_note_media($db,$note,$uid) as $m){
        echo work_render_player($m);
        if($edit)echo work_form_start('detach','note',(int)$m['id']).'<input type="hidden" name="note" value="'.$note.'"><button class="btn mini">جدا کردن از یادداشت</button></form>';
    }
    if($edit){
        $q=$db->prepare('SELECT id,title FROM work_media WHERE user_id=? AND deleted_at IS NULL AND id NOT IN (SELECT media_id FROM work_notes WHERE note_id=?) ORDER BY id DESC LIMIT 250');$q->execute([$uid,$note]);
        echo work_form_start('attach','note',0,'class="stack"').'<input type="hidden" name="note" value="'.$note.'"><label>اتصال از کتابخانه<select required name="media_id"><option value="">انتخاب کنید</option>';
        foreach($q as $m)echo '<option value="'.(int)$m['id'].'">'.e($m['title']).'</option>';
        echo '</select></label><button class="btn">اتصال</button></form>';
    }
    echo '</details>';
}

function work_bulk_bar(PDO $db,int $uid,string $kind,string $module): void {
    if(!module_user_can($db,$uid,$module,'delete'))return;
    echo work_form_start('list-trash',$kind,0,'id="work-bulk-'.$kind.'" class="panel work-bulk" data-bulk-select data-confirm="موارد انتخاب‌شده به سطل زباله بروند؟"')
        .'<label><input type="checkbox" data-bulk-all> انتخاب همهٔ موارد این نما</label> <output data-bulk-count></output> <button class="btn danger">انتقال به سطل زباله</button></form>';
}
function work_bulk_checkbox(PDO $db,int $uid,string $kind,string $module,int $id): string {
    return module_user_can($db,$uid,$module,'delete')?'<label class="work-bulk-box"><input type="checkbox" name="ids[]" value="'.$id.'" form="work-bulk-'.$kind.'" aria-label="انتخاب برای انتقال به سطل زباله"> <small>حذف گروهی</small></label>':'';
}
function work_path_claimed(PDO $db,string $slug): bool {
    $q=$db->prepare('SELECT 1 FROM work_paths WHERE slug=?');$q->execute([$slug]);return (bool)$q->fetchColumn();
}

function work_quota_check(PDO $db,array $config,int $uid,int $size): void {
    $q=$db->prepare('SELECT COALESCE(SUM(file_size),0) FROM user_files WHERE user_id=?');$q->execute([$uid]);
    $cap=max(1,(int)($config['max_library_total_mb']??2048))*1048576;
    $free=disk_free_space(ensure_upload_dir($config));
    if((int)$q->fetchColumn()+$size>$cap||($free!==false&&$free<$size+16777216))throw new InvalidArgumentException('سهمیه یا فضای خالی کافی نیست.');
}
function work_pager(string $page,int $n,bool $more,array $filters=[]): void {
    if($n<=1&&!$more)return;
    echo '<nav class="pagination panel" aria-label="صفحه‌بندی">';
    if($n>1)echo '<a class="btn" href="'.e(url($page,$filters+['p'=>$n-1])).'">قبلی</a>';
    if($more)echo '<a class="btn" href="'.e(url($page,$filters+['p'=>$n+1])).'">بعدی</a>';
    echo '</nav>';
}

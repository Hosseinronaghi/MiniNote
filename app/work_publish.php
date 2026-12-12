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
    sqlite_add_column($db,'work_publications','show_section INTEGER NOT NULL DEFAULT 0');
    sqlite_add_column($db,'work_publications','show_front INTEGER NOT NULL DEFAULT 0');
    sqlite_add_column($db,'work_media',"captions_vtt TEXT NOT NULL DEFAULT ''");
}
function work_editor_placement_input(array $post): array
{
    $input=['placement_form'=>'1','status'=>is_string($post['editor_status']??null)?$post['editor_status']:'private'];
    foreach(['show_home','show_section','show_front'] as $name)if(($post['editor_'.$name]??null)==='1')$input[$name]='1';
    if(is_string($post['editor_password']??null))$input['password']=$post['editor_password'];
    if(isset($post['editor_full'])){
        $input['full_publication']='1';
        foreach(['title','slug','description','cover_id','allow_download','allow_index'] as $key)
            if(is_string($post['editor_'.$key]??null))$input[$key]=$post['editor_'.$key];
    }
    return $input;
}
function work_save_publication(PDO $db,int $uid,string $kind,int $id,array $entity,array $input): void
{
    $read=static fn(string $k): string=>is_string($input[$k]??null)?trim($input[$k]):'';
    $old=work_publication($db,$kind,$id);
    $status=$read('status');
    $title=text_substr($read('title')?:($entity['title']??''),0,200);
    $slug=public_slugify($read('slug')?:($old['slug']??$title));
    if($read('slug')===''&&!$old){
        $fallback='item-'.$kind.'-'.$id;
        if($slug===''||!work_slug_available($db,$slug,$kind,$id))$slug=$fallback;
        while(!work_slug_available($db,$slug,$kind,$id))$slug=$fallback.'-'.bin2hex(random_bytes(3));
    }
    if($slug===''||$title===''||!in_array($status,['private','public','unlisted','password'],true))throw new InvalidArgumentException('عنوان، وضعیت و آدرس معتبر لازم است.');
    if(!work_slug_available($db,$slug,$kind,$id))throw new InvalidArgumentException('این آدرس رزرو شده یا قبلاً استفاده شده است.');
    $hash=$old['password_hash']??'';
    if($status==='password'){
        $pw=$read('password');
        if($pw!==''&&(strlen($pw)<8||strlen($pw)>72))throw new InvalidArgumentException('رمز باید بین ۸ تا ۷۲ بایت باشد.');
        if($pw!=='')$hash=password_hash($pw,PASSWORD_DEFAULT);
        if($hash==='')throw new InvalidArgumentException('رمز لازم است.');
    }else $hash='';
    $cover=$old['cover_id']??null;
    if(isset($input['cover_id'])&&module_user_can($db,$uid,'files','view')){
        $cover=(int)$read('cover_id')?:null;
        if($cover){
            $query=$db->prepare("SELECT 1 FROM user_files WHERE id=? AND user_id=? AND mime_type IN ('image/jpeg','image/png','image/webp','image/avif','image/gif')");$query->execute([$cover,$uid]);
            if(!$query->fetchColumn())throw new InvalidArgumentException('تصویر جلد معتبر نیست.');
        }
    }
    $placementForm=isset($input['placement_form']);
    $list=(int)isset($input['show_home']);
    $section=$placementForm?(int)isset($input['show_section']):(int)($old['show_section']??0);
    $front=$placementForm?(int)isset($input['show_front']):(int)($old['show_front']??0);
    $index=$placementForm && !isset($input['full_publication'])?(int)($old['allow_index']??0):(int)isset($input['allow_index']);
    $download=$placementForm && !isset($input['full_publication'])?(int)($old['allow_download']??0):(int)isset($input['allow_download']);
    $description=array_key_exists('description',$input)?$read('description'):(string)($old['description']??'');
    $db->prepare('INSERT INTO work_publications(user_id,kind,entity_id,title,description,status,slug,password_hash,show_home,allow_index,allow_download,cover_id,show_section,show_front) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(kind,entity_id) DO UPDATE SET title=excluded.title,description=excluded.description,status=excluded.status,slug=excluded.slug,password_hash=excluded.password_hash,show_home=excluded.show_home,allow_index=excluded.allow_index,allow_download=excluded.allow_download,cover_id=excluded.cover_id,show_section=excluded.show_section,show_front=excluded.show_front')->execute([$uid,$kind,$id,$title,text_substr($description,0,5000),$status,$slug,$hash,$list,$index,$download,$cover,$section,$front]);
    $p=work_publication($db,$kind,$id);
    $db->prepare('INSERT OR IGNORE INTO work_paths VALUES(?,?)')->execute([$slug,$p['id']]);
    if($kind==='note'){
        $db->prepare("INSERT INTO public_listings(user_id,entity_type,entity_id,public_slug,is_public,private_override,show_on_home,allow_feedback,created_at,updated_at) VALUES(?,'note',?,?,0,1,0,0,?,?) ON CONFLICT(user_id,entity_type,entity_id) DO UPDATE SET is_public=0,private_override=1,show_on_home=0,updated_at=excluded.updated_at")->execute([$uid,$id,public_unique_slug($db,'note','note-'.$id,'',$id),now(),now()]);
        $db->prepare("UPDATE public_shares SET is_active=0 WHERE user_id=? AND entity_type='note' AND entity_id=?")->execute([$uid,$id]);
    }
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
function work_render_player(array $m,?array $p=null,bool $standalone=false): string {
    $html='<figure class="work-player'.($standalone?' work-player-featured':'').'">'.($standalone?'':'<figcaption>'.e($m['title']).'</figcaption>');
    if(in_array($m['source'],['youtube','aparat','vimeo'],true)){
        [$src,$link]=match($m['source']){
            'youtube'=>['https://www.youtube-nocookie.com/embed/','https://www.youtube.com/watch?v='],
            'aparat'=>['https://www.aparat.com/video/video/embed/videohash/','https://www.aparat.com/v/'],
            'vimeo'=>['https://player.vimeo.com/video/','https://vimeo.com/'],
        };
        $src.=rawurlencode($m['locator']).($m['source']==='aparat'?'/vt/frame':'');$link.=rawurlencode($m['locator']);
        $html.='<div class="work-embed-stage" data-embed-stage hidden><button type="button" class="btn" data-work-embed="'.e($src).'" hidden>بارگذاری پخش‌کنندهٔ سرویس</button></div><a href="'.e($link).'" target="_blank" rel="noopener noreferrer">بازکردن منبع</a>';
    }else{
        $src=$m['source']==='file'?work_media_link($m,$p):normalize_http_url($m['locator']);
        if($m['source']==='link'||preg_match('~\.m3u8(?:[?#]|$)~i',$src)){
            $html.='<a href="'.e($src).'" target="_blank" rel="noopener noreferrer">بازکردن منبع</a>';
        }
        if($m['source']!=='link'){
            $tag=$m['kind']==='audio'?'audio':'video';
            $track=!empty($m['captions_vtt'])?'<track kind="subtitles" srclang="fa" label="زیرنویس" src="'.e(work_media_link($m,$p)).'&amp;captions=1">':'';
            $html.='<div class="work-player-stage work-stage-'.$tag.'" data-player-stage><'.$tag.' controls playsinline preload="metadata" data-work-player="'.(int)$m['id'].'" aria-label="'.e($m['title']).'" src="'.e($src).'">'.$track.'</'.$tag.'></div>'
                .'<div class="work-controls" data-player-controls hidden><input type="range" min="0" max="0" step="0.1" value="0" aria-label="موقعیت پخش" data-player-seek><div class="work-control-row"><button type="button" class="btn mini" data-player-play>پخش</button><button type="button" class="btn mini" data-player-jump="-10" aria-label="۱۰ ثانیه عقب">۱۰−</button><button type="button" class="btn mini" data-player-jump="10" aria-label="۱۰ ثانیه جلو">۱۰+</button><output dir="ltr" data-player-clock>۰:۰۰ / —</output><button type="button" class="btn mini" data-player-mute>بی‌صدا</button><input type="range" min="0" max="1" step="0.05" value="1" aria-label="بلندی صدا" data-player-volume><details class="work-play-settings"><summary>تنظیمات پخش</summary><label>سرعت <select data-work-speed><option value="0.5">۰٫۵</option><option value="0.75">۰٫۷۵</option><option value="1" selected>۱</option><option value="1.25">۱٫۲۵</option><option value="1.5">۱٫۵</option><option value="2">۲</option></select></label>'.($tag==='video'?'<button type="button" class="btn mini" data-player-full hidden>تمام‌صفحه</button><button type="button" class="btn mini" data-player-pip hidden>تصویر در تصویر</button>':'').($track!==''?'<button type="button" class="btn mini" data-player-captions aria-pressed="false">زیرنویس</button>':'').'</details></div><p data-player-message role="status" hidden></p>'.($tag==='audio'&&$track!==''?'<p class="work-audio-cue" dir="auto" data-player-cue hidden></p>':'').'</div>';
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
function work_public_destinations(PDO $db,string $where,int $limit=100,string $search='',string $category='',string $kind=''): array
{
    $column=['publications'=>'show_home','section'=>'show_section','front'=>'show_front'][$where]??null;
    if(!$column)return [];
    $sql=[];
    $notes=module_public_enabled($db,'notes');
    $media=module_public_enabled($db,'files');
    if($notes&&$kind!=='media')$sql[]="SELECT p.*, 'note' media_kind,n.category item_category,n.updated_at item_updated FROM work_publications p JOIN notes n ON n.id=p.entity_id AND n.user_id=p.user_id AND n.is_archived=0 WHERE p.kind='note'";
    if($media&&$category===''&&$kind!=='note')$sql[]="SELECT p.*,m.kind media_kind,'' item_category,m.updated_at item_updated FROM work_publications p JOIN work_media m ON m.id=p.entity_id AND m.user_id=p.user_id AND m.deleted_at IS NULL WHERE p.kind='media'";
    if(!$sql)return [];
    $sql='SELECT p.* FROM ('.implode(' UNION ALL ',$sql).") p JOIN users u ON u.id=p.user_id AND u.is_active=1 WHERE p.status='public' AND p.".$column.'=1';
    $args=[];
    if($search!==''){$sql.=" AND (p.title LIKE ? ESCAPE '!' OR p.description LIKE ? ESCAPE '!')";$args[]='%'.like_escape($search).'%';$args[]=$args[0];}
    if($category!==''){$sql.=' AND p.item_category=?';$args[]=$category;}
    $q=$db->prepare($sql.' ORDER BY p.id DESC LIMIT '.max(1,min(250,$limit)));$q->execute($args);return $q->fetchAll();
}
function work_public_cards(array $rows): void
{
    foreach($rows as $item){
        $kind=['note'=>'یادداشت','audio'=>'صدا','video'=>'ویدیو'][$item['media_kind']]??'محتوا';
        echo '<a class="public-library-card" href="'.e(work_url($item['slug'])).'"><div><small>'.e($kind).'</small><h2>'.e($item['title']).'</h2>'.($item['description']!==''?'<p>'.e($item['description']).'</p>':'').'</div></a>';
    }
}
function work_public_view(PDO $db,array $config,string $slug): void {
    header('Cache-Control: private, no-store');
    if($slug===''){
        public_render_head('انتشارها',$config);public_render_header($config);
        echo '<main id="mn-main" class="public-list-shell"><h1>انتشارها</h1><div class="card-grid">';
        work_public_cards(work_public_destinations($db,'publications'));
        echo '</div></main>';work_public_end();
    }
    $q=$db->prepare('SELECT p.* FROM work_paths w JOIN work_publications p ON p.id=w.publication_id WHERE w.slug=?');$q->execute([$slug]);$p=$q->fetch();
    $entity=$p&&$p['status']!=='private'?work_publication_entity($db,$p):null;
    if(!$entity){http_response_code(404);public_render_head('پیدا نشد',$config,true);echo '<main id="mn-main" class="public-list-shell">صفحه پیدا نشد.</main>';work_public_end();}
    if(!work_publication_allowed($p)){
        public_render_head('انتشار رمزدار',$config,true);
        echo '<main id="mn-main" class="public-list-shell"><form class="panel stack" method="post" action="'.e(app_base_url().'/work-action.php').'">'.csrf_field().'<input type="hidden" name="unlock" value="'.(int)$p['id'].'"><label>رمز انتشار<input type="password" name="password" required></label><button class="btn primary">باز کردن</button>';
        if($msg=take_flash())echo '<p role="status">'.e($msg['message']).'</p>';
        echo '</form></main>';work_public_end();
    }
    $canonical=work_url($p['slug']);
    $current=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
    if($slug!==$p['slug']||(!empty($config['work_friendly_urls'])&&is_string($current)&&$current!==''&&rawurldecode($current)!==rawurldecode((string)parse_url($canonical,PHP_URL_PATH)))){
        header('Location: '.$canonical,true,302);exit;
    }
    public_render_head($p['title'],$config,$p['status']!=='public'||!(int)$p['allow_index']);public_render_header($config);
    $document=$p['kind']==='note'?note_html_render($db,(int)$entity['id']):'';
    echo '<main id="mn-main" class="public-item-shell'.($document!==''?' mn-document-page':'').'"><article class="public-content-card work-public-publication"><p class="mn-eyebrow"><span></span> انتشار مینی‌نوت</p><h1>'.e($p['title']).'</h1><p>'.nl2br(e($p['description'])).'</p>';
    if(!empty($p['cover_id']))echo '<img class="work-cover" loading="lazy" decoding="async" alt="" src="'.e(app_base_url().'/work-file.php?cover=1&publication='.(int)$p['id']).'">';
    if($p['kind']==='note'){
        echo '<div class="public-note-body">'.note_body_html($entity['body']).'</div>'.$document;
        foreach(work_note_media($db,(int)$p['entity_id'],(int)$p['user_id']) as $m)echo work_render_player($m,$p);
    }else echo work_render_player($entity,$p,true);
    echo '</article></main>';work_public_end();
}
function work_public_end(): void {
    public_render_end();
}

function work_slug_available(PDO $db,string $slug,string $kind,int $id): bool {
    if(preg_match('/^(project|note|checklist|link)-[0-9]+$/D',$slug)||in_array($slug,['api','admin','login','logout','dashboard','app','share','bookmark','files','file','links','notes','projects','assets','storage','action','public-action','download','go','index','setup','settings','archive','search','work','w','p','n','c','plugins','tools','tests'],true))return false;
    $q=$db->prepare("SELECT 1 FROM public_listings WHERE entity_type IN ('project','note','checklist') AND public_slug=? COLLATE NOCASE AND NOT (entity_type=? AND entity_id=?)");$q->execute([$slug,$kind,$id]);if($q->fetchColumn())return false;
    $q=$db->prepare('SELECT p.kind,p.entity_id FROM work_paths w JOIN work_publications p ON p.id=w.publication_id WHERE w.slug=?');$q->execute([$slug]);$row=$q->fetch();
    return !$row||($row['kind']===$kind&&(int)$row['entity_id']===$id);
}
function work_form_start(string $op,string $kind='',int $id=0,string $options=''): string {
    return '<form method="post" action="work-action.php" '.$options.'>'.csrf_field().'<input type="hidden" name="op" value="'.e($op).'"><input type="hidden" name="kind" value="'.e($kind).'"><input type="hidden" name="id" value="'.$id.'">';
}
function work_placement_labels(string $kind): array
{
    return ['show_home'=>'فهرست انتشارها','show_section'=>$kind==='note'?'فهرست یادداشت‌های عمومی':'بخش فایل‌ها: صدا و ویدیو','show_front'=>'صفحهٔ اول سایت'];
}
function work_editor_placement(PDO $db,int $uid,string $kind,int $id,string $form): void
{
    if(!module_user_can($db,$uid,$kind==='note'?'notes':'files','publish'))return;
    $p=$id?work_publication($db,$kind,$id):null;
    $active=$p['status']??($id?'':'private');
    $attr=' form="'.e($form).'"';
    echo '<details class="panel studio-save work-placement"><summary class="mn-publish-summary">انتشار و محل نمایش</summary><div class="stack">';
    echo '<input type="hidden" name="editor_placement" value="1"'.$attr.'><input type="hidden" name="editor_full" value="1"'.$attr.'><label>دسترسی<select name="editor_status"'.$attr.'>';
    $statuses=['private'=>'خصوصی','public'=>'عمومی','unlisted'=>'فقط با آدرس','password'=>'رمزدار'];
    if($id&&!$p)$statuses=[''=>'حفظ تنظیمات قبلی']+$statuses;
    foreach($statuses as $k=>$label)echo '<option value="'.$k.'"'.($active===$k?' selected':'').'>'.$label.'</option>';
    echo '</select></label>';
    if($kind==='note'&&$id&&!$p)echo '<small>تغییر دسترسی، لینک اشتراک قدیمی را غیرفعال می‌کند.</small>';
    echo '<div class="work-placement-choices" data-public-only><b>نمایش در</b>';
    foreach(work_placement_labels($kind) as $k=>$label)echo '<label class="check-line"><input type="checkbox" name="editor_'.$k.'" value="1"'.(($p[$k]??0)?' checked':'').$attr.'> '.e($label).'</label>';
    echo '</div><label data-password-only>رمز انتشار<input name="editor_password" type="password" minlength="8" maxlength="72" autocomplete="new-password"'.$attr.'></label>';
    echo '<details data-publish-extra><summary>آدرس، عنوان و جلد</summary><div class="stack">';
    foreach(['slug'=>'نشانی کوتاه','title'=>'عنوان انتشار','description'=>'معرفی'] as $key=>$label){
        echo '<label>'.$label;
        if($key==='description')echo '<textarea name="editor_description" rows="4"'.$attr.'>'.e($p[$key]??'').'</textarea>';
        else echo '<input name="editor_'.$key.'" maxlength="'.($key==='slug'?90:200).'" placeholder="خودکار از عنوان" value="'.e($p[$key]??'').'"'.$attr.'>';
        echo '</label>';
    }
    if(module_user_can($db,$uid,'files','view')){
        $q=$db->prepare("SELECT id,original_name FROM user_files WHERE user_id=? AND mime_type IN ('image/jpeg','image/png','image/webp','image/avif','image/gif') ORDER BY (id=?) DESC,id DESC LIMIT 250");$q->execute([$uid,$p['cover_id']??0]);
        echo '<label>تصویر جلد<select name="editor_cover_id"'.$attr.'><option value="0">بدون جلد</option>';
        foreach($q as $file)echo '<option value="'.(int)$file['id'].'"'.((int)($p['cover_id']??0)===(int)$file['id']?' selected':'').'>'.e($file['original_name']).'</option>';
        echo '</select></label>';
    }
    foreach(['allow_index'=>'نمایه‌سازی در جست‌وجوی عمومی','allow_download'=>'دکمهٔ دانلود فایل'] as $k=>$label)
        echo '<label class="check-line"><input type="checkbox" name="editor_'.$k.'" value="1"'.(!empty($p[$k])?' checked':'').$attr.'>'.$label.'</label>';
    echo '</div></details><p class="muted" data-placement-help>با ذخیرهٔ محتوا، دسترسی و محل نمایش هم ذخیره می‌شوند.</p></div></details>';
}
function work_render_library(PDO $db,int $uid,int $id): void {
    $m=$id?work_media_row($db,$id,$uid):null;$trash=isset($_GET['trash']);
    $canSave=module_user_can($db,$uid,'files',$id?'edit':'create');
    if(!$trash&&($id||isset($_GET['new']))){
        if($id&&!$m){echo '<p class="empty">رسانه پیدا نشد.</p>';return;}
        studio_render_media_editor($db,$uid,$m,($_GET['kind']??'')==='audio'?'audio':'video');return;
    }
    echo '<div class="page-head mn-media-head"><div><p class="mn-eyebrow"><span></span> کتابخانهٔ رسانه</p><h1>'.($trash?'سطل زبالهٔ رسانه':'صدا و ویدیو').'</h1></div><div class="head-actions"><a class="btn ghost" href="'.e(url('media-library',$trash?[]:['trash'=>1])).'">'.($trash?'کتابخانه':'سطل زباله').'</a><a class="btn ghost" href="'.e(work_url()).'">ویترین انتشارها</a>';
    if(!$trash&&$canSave)echo '<a class="btn primary" href="'.e(url('compose')).'">محتوای جدید</a>';
    echo '</div></div>';
    $q=$db->prepare("SELECT m.id,m.title,m.kind,p.status,p.slug,p.show_home FROM work_media m LEFT JOIN work_publications p ON p.kind='media' AND p.entity_id=m.id AND p.user_id=m.user_id WHERE m.user_id=? AND m.deleted_at IS ".($trash?'NOT ':'').'NULL ORDER BY m.id DESC LIMIT 37 OFFSET ?');
    $page=min(10000,max(1,request_int('p')));$q->bindValue(1,$uid,PDO::PARAM_INT);$q->bindValue(2,($page-1)*36,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll();
    $allowed=module_user_can($db,$uid,'files',$trash?'create':'delete');
    if($allowed&&$rows)echo work_form_start($trash?'restore':'trash','media',0,'id="work-bulk-media" class="work-bulk" data-bulk-select data-confirm="عملیات روی رسانه‌های انتخاب‌شده انجام شود؟"').work_bulk_controls($trash?'بازگردانی':'انتقال به سطل زباله',$trash?false:true).'</form>';
    echo '<div class="mn-media-list">';
    foreach(array_slice($rows,0,36) as $item){
        $status=$item['status']??'private';
        $name=$item['kind']==='audio'?'صدا':'ویدیو';
        $label=['public'=>'عمومی','unlisted'=>'فهرست‌نشده','password'=>'رمزدار','private'=>'پیش‌نویس'][$status]??'پیش‌نویس';
        echo '<article class="panel mn-media-row">';
        if($allowed)echo work_choice_input('media',(int)$item['id'],'انتخاب '.$item['title']);
        echo '<div class="mn-media-name"><span class="badge">'.e($name).'</span><b>'.e($item['title']).'</b></div>';
        if(!$trash){
            echo '<div class="head-actions"><span class="badge">'.e($label).'</span>';
            if($status!=='private'&&module_public_enabled($db,'files'))echo '<a class="btn mini ghost" href="'.e(work_url($item['slug'])).'">صفحهٔ انتشار</a>';
            echo '<a class="btn mini" href="'.e(url('media-library',['id'=>$item['id']])).'">ویرایش</a></div>';
        }
        echo '</article>';
    }
    echo '</div>';
    if(!$rows)echo '<p class="empty">رسانه‌ای در این صفحه نیست.</p>';
    work_pager('media-library',$page,count($rows)>36,$trash?['trash'=>1]:[]);

}
function work_render_note_panel(PDO $db,int $uid,int $note,string $title,bool $includePublish=true): void {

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

function work_bulk_controls(string $action,bool $danger=true): string {
    return '<label class="work-bulk-label"><input type="checkbox" data-bulk-all><span>انتخاب همهٔ این صفحه</span></label><div class="work-bulk-actions"><output data-bulk-count aria-live="polite"></output><button class="btn mini '.($danger?'danger':'').' " data-bulk-action>'.e($action).'</button></div>';
}
function work_bulk_bar(PDO $db,int $uid,string $kind,string $module): void {
    if(!module_user_can($db,$uid,$module,'delete'))return;
    echo work_form_start('list-trash',$kind,0,'id="work-bulk-'.$kind.'" class="work-bulk" data-bulk-select data-confirm="موارد انتخاب‌شده به سطل زباله بروند؟"').work_bulk_controls('انتقال به سطل زباله').'</form>';
}
function work_choice_input(string $kind,int $id,string $label): string {
    return '<label class="work-bulk-box"><input type="checkbox" name="ids[]" value="'.$id.'" form="work-bulk-'.e($kind).'" aria-label="'.e($label).'"></label>';
}
function work_bulk_checkbox(PDO $db,int $uid,string $kind,string $module,int $id): string {
    return module_user_can($db,$uid,$module,'delete')?work_choice_input($kind,$id,'انتخاب برای انتقال به سطل زباله'):'';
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

function work_render_publications(PDO $db,int $uid): void
{
    echo '<div class="page-head"><div><p class="mn-eyebrow"><span></span> ویترین</p><h1>انتشارها</h1><p class="muted">صفحه‌های عمومی، فهرست‌نشده، رمزدار و پیش‌نویس‌ را یک‌جا ببینید.</p></div><a class="btn" href="'.e(work_url()).'">نمای عمومی →</a></div>';
    $q=$db->prepare('SELECT * FROM work_publications WHERE user_id=? ORDER BY id DESC LIMIT 100');$q->execute([$uid]);$shown=0;
    echo '<section class="mn-publish-list">';
    foreach($q as $r){
        $kind=$r['kind'];$id=(int)$r['entity_id'];$module=$kind==='note'?'notes':'files';
        if(!module_user_can($db,$uid,$module,'view'))continue;
        if($kind==='note'?!owned_row($db,'notes',$id,$uid):!work_media_row($db,$id,$uid))continue;
        $label=['public'=>'عمومی','unlisted'=>'فهرست‌نشده','password'=>'رمزدار','private'=>'پیش‌نویس'][$r['status']]??'خصوصی';
        echo '<article class="panel mn-publish-row"><div><span class="badge">'.e($label).'</span><h2>'.e($r['title']).'</h2><small dir="ltr">'.e($r['slug']).'</small></div><div class="head-actions"><a class="btn" href="'.e(url($kind==='note'?'note':'media-library',['id'=>$id])).'">تنظیمات</a>';
        if($r['status']!=='private')echo '<a class="btn ghost" href="'.e(work_url($r['slug'])).'">بازکردن →</a>';
        echo '</div></article>';$shown++;
    }
    foreach(['note'=>'notes','project'=>'projects','checklist'=>'checklists'] as $kind=>$module){
        if(!module_user_can($db,$uid,$module,'view'))continue;
        $table=['note'=>'notes','project'=>'projects','checklist'=>'checklists'][$kind];
        $q=$db->prepare("SELECT e.id,e.title,pl.public_slug FROM $table e JOIN public_listings pl ON pl.entity_type=? AND pl.entity_id=e.id AND pl.user_id=e.user_id WHERE e.user_id=? AND e.is_archived=0 AND pl.is_public=1 ORDER BY e.id DESC LIMIT 50");
        $q->execute([$kind,$uid]);
        foreach($q as $r){
            echo '<article class="panel mn-publish-row"><div><span class="badge">عمومی</span><h2>'.e($r['title']).'</h2><small dir="ltr">'.e($r['public_slug']).'</small></div><div class="head-actions"><a class="btn" href="'.e(url($kind,['id'=>$r['id']])).'">تنظیمات</a><a class="btn ghost" href="'.e(public_item_url($kind,$r['public_slug'])).'">بازکردن →</a></div></article>';$shown++;
        }
    }
    if(!$shown)echo '<p class="empty">هنوز انتشاری از فرم جدید ثبت نشده است.</p>';
    echo '</section>';
}

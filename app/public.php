<?php

function public_entity_tables(): array
{
    return ['note'=>'notes','checklist'=>'checklists','project'=>'projects','link'=>'links'];
}

function public_entity_labels(): array
{
    return ['note'=>'یادداشت','checklist'=>'چک‌لیست','project'=>'پروژه','link'=>'پیوند'];
}

function public_section_settings_row(PDO $db,int $uid,string $type): ?array
{
    $q=$db->prepare('SELECT * FROM public_section_settings WHERE user_id=? AND entity_type=? LIMIT 1');
    $q->execute([$uid,$type]);
    return $q->fetch() ?: null;
}

function public_section_selected_categories(PDO $db,int $uid,string $type): array
{
    $q=$db->prepare('SELECT category_key FROM public_section_categories WHERE user_id=? AND entity_type=? ORDER BY category_key');
    $q->execute([$uid,$type]);
    return array_values(array_map(static fn($r)=>(string)$r['category_key'],$q->fetchAll()));
}

function public_row_category(PDO $db,string $type,array $row): string
{
    if($type==='note'||$type==='project') return normalize_content_category((string)($row['category']??'عمومی'));
    if($type==='link'){
        $path=trim((string)($row['folder']??''));
        if($path!==''){
            $parts=preg_split('~\s*(?:/|›|»|>)\s*~u',$path) ?: [];
            foreach($parts as $part){
                $part=trim($part);
                if($part!=='' && !in_array(text_lower($part),['toolbar','menu','bookmarks toolbar','other bookmarks'],true)) return text_substr($part,0,80);
            }
        }
        $types=link_types($db,(int)$row['user_id']);
        return (string)($types[$row['link_type']??'other'][0] ?? 'بدون پوشه');
    }
    return 'عمومی';
}

function public_section_categories_available(PDO $db,int $uid,string $type): array
{
    $map=public_entity_tables();
    if(!isset($map[$type]) || !in_array($type,['note','project','link'],true)) return [];
    $arch=in_array($type,['note','project'],true)?' AND is_archived=0':'';
    $q=$db->prepare('SELECT * FROM '.$map[$type].' WHERE user_id=?'.$arch.' ORDER BY updated_at DESC LIMIT 3000');
    $q->execute([$uid]);
    $out=[];
    foreach($q as $r){$cat=public_row_category($db,$type,$r);if($cat!=='')$out[$cat]=($out[$cat]??0)+1;}
    arsort($out,SORT_NUMERIC);
    return $out;
}

function public_section_allows_row(PDO $db,string $type,array $row,?array $settings=null,?array $selected=null): bool
{
    if(!in_array($type,['note','project','link'],true)) return false;
    $settings ??= public_section_settings_row($db,(int)$row['user_id'],$type);
    if(!$settings) return false;
    $mode=(string)$settings['publish_mode'];
    if($mode==='all') return true;
    if($mode==='categories'){
        $selected ??= public_section_selected_categories($db,(int)$row['user_id'],$type);
        return in_array(public_row_category($db,$type,$row),$selected,true);
    }
    return false;
}

function public_auto_slug(string $type,int $id): string { return $type.'-'.$id; }

function render_public_section_panel(PDO $db,int $uid,string $type): void
{
    if(!in_array($type,['note','project','link'],true)) return;
    $row=public_section_settings_row($db,$uid,$type);
    $mode=(string)($row['publish_mode']??'individual');
    $show=(int)($row['show_on_home']??0)===1;
    $selected=public_section_selected_categories($db,$uid,$type);
    $cats=public_section_categories_available($db,$uid,$type);
    $label=$type==='note'?'یادداشت‌ها':($type==='project'?'پروژه‌ها':'پیوندها');
    $catLabel=$type==='link'?'پوشه‌ها':'دسته‌ها';
    echo '<details class="panel collapsible-panel section-publish-panel" data-collapse-key="public-section-'.e($type).'"><summary class="collapse-summary"><div><h3>انتشار عمومی بخش '.$label.'</h3><p class="muted">فقط موارد تکی، کل بخش یا '.$catLabel.'ی مشخص را منتشر کن.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="public_section_save"><input type="hidden" name="entity_type" value="'.e($type).'"><div class="publish-mode-grid">';
    echo '<label><input type="radio" name="publish_mode" value="individual" '.($mode==='individual'?'checked':'').'><span><b>فقط انتخاب تکی</b><small>فقط مواردی که جداگانه عمومی شده‌اند.</small></span></label>';
    echo '<label><input type="radio" name="publish_mode" value="all" '.($mode==='all'?'checked':'').'><span><b>کل بخش</b><small>همه موارد فعال این بخش عمومی می‌شوند.</small></span></label>';
    echo '<label><input type="radio" name="publish_mode" value="categories" '.($mode==='categories'?'checked':'').'><span><b>'.$catLabel.'ی انتخابی</b><small>همه موارد داخل '.$catLabel.'ی انتخاب‌شده.</small></span></label></div>';
    if($cats){
        echo '<div class="public-category-options"><span>'.$catLabel.'ی قابل انتشار</span><div>';
        foreach($cats as $cat=>$count) echo '<label><input type="checkbox" name="public_categories[]" value="'.e($cat).'" '.(in_array($cat,$selected,true)?'checked':'').'><span>'.e($cat).'</span><small>'.(int)$count.'</small></label>';
        echo '</div></div>';
    }
    echo '<label class="check-line"><input type="checkbox" name="show_on_home" value="1" '.($show?'checked':'').'> نمایش آخرین موارد منتشرشده این بخش در صفحه اصلی عمومی</label>';
    echo '<div class="section-publish-warning">'.($type==='link'?'اگر «کل بخش» را فعال کنی همه پیوندهای ذخیره‌شده قابل مشاهده می‌شوند؛ برای لینک‌های مدیریتی یا شخصی بهتر است «انتخاب تکی» یا «پوشه‌های انتخابی» باشد.':'انتشار دسته‌ای روی موارد فعلی و موارد جدید همان دسته اثر می‌گذارد.').'</div>';
    echo '<button class="btn primary">ذخیره تنظیمات انتشار بخش</button></form></div></details>';
}

function public_listing_row(PDO $db, int $uid, string $type, int $entityId): ?array
{
    $s=$db->prepare('SELECT * FROM public_listings WHERE user_id=? AND entity_type=? AND entity_id=? LIMIT 1');
    $s->execute([$uid,$type,$entityId]);
    return $s->fetch() ?: null;
}

function public_listing_owned(PDO $db, int $uid, string $type, int $entityId): bool
{
    $map=public_entity_tables();
    if (!isset($map[$type])) return false;
    $s=$db->prepare('SELECT 1 FROM '.$map[$type].' WHERE id=? AND user_id=?');
    $s->execute([$entityId,$uid]);
    return (bool)$s->fetchColumn();
}

function public_entity_row(PDO $db, string $type, int $entityId, int $uid): ?array
{
    $map=public_entity_tables();
    if (!isset($map[$type])) return null;
    $s=$db->prepare('SELECT * FROM '.$map[$type].' WHERE id=? AND user_id=? LIMIT 1');
    $s->execute([$entityId,$uid]);
    return $s->fetch() ?: null;
}

function public_slugify(string $value): string
{
    $value=trim(text_lower($value));
    $value=preg_replace('/[\x{200c}\x{200d}]+/u','-',$value) ?? $value;
    $value=preg_replace('/[^\p{L}\p{N}_-]+/u','-',$value) ?? $value;
    $value=preg_replace('/-+/u','-',$value) ?? $value;
    $value=trim($value,'-_');
    return text_substr($value,0,90);
}

function public_unique_slug(PDO $db, string $type, string $desired, string $title, int $entityId, int $listingId=0): string
{
    $base=public_slugify($desired !== '' ? $desired : $title);
    $reserved=['login','logout','dashboard','app','share','bookmark','files','file','links','notes','projects','assets','storage','action','public-action','download','go','index','setup','settings','archive','search'];
    if(in_array(strtolower($base),$reserved,true)) $base=$type.'-'.$base;
    if ($base==='') $base=$type.'-'.$entityId;
    $candidate=$base;
    $i=2;
    $q=$db->prepare('SELECT id FROM public_listings WHERE entity_type=? AND public_slug=? AND id<>? LIMIT 1');
    while (true) {
        $q->execute([$type,$candidate,$listingId]);
        if (!$q->fetchColumn()) return $candidate;
        $candidate=$base.'-'.$i++;
        if ($i>999) return $base.'-'.substr(bin2hex(random_bytes(4)),0,6);
    }
}

function app_base_url(): string
{
    $https=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || ((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https');
    $scheme=$https?'https':'http';
    $host=$_SERVER['HTTP_HOST'] ?? 'localhost';
    // Derive the public app path from the physical application directory, not
    // SCRIPT_NAME. Some Apache rewrite/shared-host setups expose /share/... as
    // SCRIPT_NAME, which previously made CSS/JS point at /share/assets/....
    $doc=isset($_SERVER['DOCUMENT_ROOT'])?realpath((string)$_SERVER['DOCUMENT_ROOT']):false;
    $app=realpath(dirname(__DIR__));
    $path='';
    if($doc && $app && str_starts_with(str_replace('\\','/',$app),rtrim(str_replace('\\','/',$doc),'/').'/')){
        $path=substr(str_replace('\\','/',$app),strlen(rtrim(str_replace('\\','/',$doc),'/')));
    } else {
        $script=(string)($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $path=rtrim(str_replace('\\','/',dirname($script)),'/.');
    }
    return $scheme.'://'.$host.rtrim($path,'/');
}

function media_entity_contexts(PDO $db,string $type,int $id): array
{
    $projects=[];$checklists=[];
    if($type==='project_stage'){$q=$db->prepare('SELECT project_id FROM project_stages WHERE id=?');$q->execute([$id]);if($v=(int)$q->fetchColumn())$projects[$v]=1;}
    elseif($type==='project_template_item'){$q=$db->prepare('SELECT project_id FROM project_stage_template_items WHERE id=?');$q->execute([$id]);if($v=(int)$q->fetchColumn())$projects[$v]=1;}
    elseif($type==='project_checklist_item'){$q=$db->prepare('SELECT project_id FROM project_stage_checklist_items WHERE id=?');$q->execute([$id]);if($v=(int)$q->fetchColumn())$projects[$v]=1;}
    elseif($type==='template_stage'){$q=$db->prepare('SELECT DISTINCT ps.project_id FROM project_stage_template_items i JOIN project_stages ps ON ps.id=i.stage_id WHERE i.template_stage_id=? AND i.sync_enabled=1');$q->execute([$id]);foreach($q as$r)$projects[(int)$r['project_id']]=1;}
    elseif($type==='checklist'){$checklists[$id]=1;}
    elseif($type==='checklist_item'){$q=$db->prepare('SELECT checklist_id FROM checklist_items WHERE id=?');$q->execute([$id]);if($v=(int)$q->fetchColumn())$checklists[$v]=1;$q=$db->prepare('SELECT DISTINCT ps.project_id FROM project_stage_checklist_items i JOIN project_stages ps ON ps.id=i.stage_id WHERE i.checklist_item_id=? AND i.sync_enabled=1');$q->execute([$id]);foreach($q as$r)$projects[(int)$r['project_id']]=1;}
    elseif($type==='project_supplement'){$q=$db->prepare('SELECT project_id FROM project_supplemental_notes WHERE id=?');$q->execute([$id]);if($v=(int)$q->fetchColumn())$projects[$v]=1;}
    $notes=[];if($type==='note')$notes[$id]=1;
    return ['project'=>array_keys($projects),'checklist'=>array_keys($checklists),'note'=>array_keys($notes)];
}
function media_entity_is_public(PDO $db,string $type,int $id): bool
{
    $ctx=media_entity_contexts($db,$type,$id);
    foreach(['project','checklist','note'] as$kind){if(empty($ctx[$kind]))continue;$allowed=[];foreach(public_all_items($db,$kind,3000) as$r)$allowed[(int)$r['id']]=1;foreach($ctx[$kind] as$eid)if(isset($allowed[$eid]))return true;}
    return false;
}
function media_entity_allowed_by_share(PDO $db,string $type,int $id,string $shareToken): bool
{
    if($shareToken==='')return false;$q=$db->prepare('SELECT * FROM public_shares WHERE token=? AND is_active=1 LIMIT 1');$q->execute([$shareToken]);$s=$q->fetch();if(!$s)return false;if(!empty($s['expires_at'])&&strtotime((string)$s['expires_at'])<time())return false;$ctx=media_entity_contexts($db,$type,$id);$kind=(string)$s['entity_type'];return in_array($kind,['project','checklist','note'],true)&&in_array((int)$s['entity_id'],$ctx[$kind]??[],true);
}

function public_home_url(): string { return app_base_url().'/'; }

function public_collection_url(string $type): string
{
    if($type==='link') return app_base_url().'/bookmark';
    $page=['project'=>'public-projects','note'=>'public-notes','checklist'=>'public-checklists'][$type] ?? 'home';
    return app_base_url().'/index.php?page='.$page;
}

function public_item_url(string $type, string $slug): string
{
    if($type==='project') return app_base_url().'/'.rawurlencode($slug);
    return app_base_url().'/index.php?page=public-item&type='.rawurlencode($type).'&slug='.rawurlencode($slug);
}

function public_feedback_hash(array $config): string
{
    $ip=(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return hash_hmac('sha256',$ip,(string)($config['session_name']??'mininote'));
}

function public_feedback_context_from_post(PDO $db): ?array
{
    $shareToken=trim((string)($_POST['share_token']??''));
    if ($shareToken!=='') {
        $q=$db->prepare('SELECT * FROM public_shares WHERE token=? AND is_active=1 AND allow_feedback=1 LIMIT 1');
        $q->execute([$shareToken]);$row=$q->fetch();
        if(!$row) return null;
        if(!empty($row['expires_at']) && strtotime((string)$row['expires_at'])<time()) return null;
        return ['user_id'=>(int)$row['user_id'],'entity_type'=>(string)$row['entity_type'],'entity_id'=>(int)$row['entity_id'],'source'=>'share','source_ref'=>$shareToken,'redirect'=>public_share_url($shareToken)];
    }
    $type=(string)($_POST['public_type']??'');
    $slug=trim((string)($_POST['public_slug']??''));
    if($type===''||$slug==='') return null;
    $q=$db->prepare('SELECT * FROM public_listings WHERE entity_type=? AND public_slug=? LIMIT 1');
    $q->execute([$type,$slug]);$row=$q->fetch();
    if(!$row) return null;
    if((int)$row['is_public']===1 && (int)$row['allow_feedback']===1)
        return ['user_id'=>(int)$row['user_id'],'entity_type'=>$type,'entity_id'=>(int)$row['entity_id'],'source'=>'public','source_ref'=>$slug,'redirect'=>public_item_url($type,$slug)];
    if($type==='project'){
        $sq=$db->prepare("SELECT * FROM public_shares WHERE user_id=? AND entity_type='project' AND entity_id=? AND is_active=1 AND allow_feedback=1 LIMIT 1");
        $sq->execute([(int)$row['user_id'],(int)$row['entity_id']]);$share=$sq->fetch();
        if($share && (empty($share['expires_at']) || strtotime((string)$share['expires_at'])>=time()))
            return ['user_id'=>(int)$row['user_id'],'entity_type'=>$type,'entity_id'=>(int)$row['entity_id'],'source'=>'slug-share','source_ref'=>$slug,'redirect'=>public_item_url($type,$slug)];
    }
    return null;
}

function public_feedback_form(string $source, string $ref, string $type, bool $enabled): string
{
    if(!$enabled) return '';
    $hidden=$source==='share'
        ? '<input type="hidden" name="share_token" value="'.e($ref).'">'
        : '<input type="hidden" name="public_type" value="'.e($type).'"><input type="hidden" name="public_slug" value="'.e($ref).'">';
    return '<section class="public-feedback-box"><div><p class="eyebrow">Feedback</p><h2>پیشنهادی داری؟</h2><p class="muted">پیشنهاد مستقیماً محتوا را تغییر نمی‌دهد و ابتدا برای صاحب این صفحه ارسال می‌شود.</p></div><form method="post" class="public-feedback-form">'.csrf_field().'<input type="hidden" name="action" value="submit_public_feedback">'.$hidden.'<input class="feedback-hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true"><div class="field-grid"><label>نام <small class="muted">اختیاری</small><input name="sender_name" maxlength="80" placeholder="نام شما"></label><label>راه ارتباطی <small class="muted">اختیاری</small><input name="contact" maxlength="160" placeholder="ایمیل، تلگرام یا…"></label></div><label>پیشنهاد<textarea name="message" rows="5" required minlength="3" maxlength="4000" placeholder="پیشنهاد یا بازخوردت را بنویس…"></textarea></label><label>لینک مرتبط <small class="muted">اختیاری</small><input type="url" name="related_url" maxlength="500" placeholder="https://..."></label><button class="btn primary">ارسال پیشنهاد</button></form></section>';
}

function public_render_head(string $title, array $config, bool $noindex=false): void
{
    $app=e($config['app_name']??'دفتر من');
    $v=e(trim((string)@file_get_contents(__DIR__.'/../VERSION')) ?: '1');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="theme-color" content="#f6f7fb">'.($noindex?'<meta name="robots" content="noindex,nofollow,noarchive">':'').'<title>'.e($title).' — '.$app.'</title><link rel="manifest" href="'.e(app_base_url()).'/manifest.webmanifest"><link rel="icon" href="'.e(app_base_url()).'/assets/app-icon.svg" type="image/svg+xml"><link rel="stylesheet" href="'.e(app_base_url()).'/assets/css/app.css?v='.$v.'"><script>try{const t=localStorage.getItem("theme");if(t==="dark")document.documentElement.dataset.theme="dark";document.documentElement.dataset.palette=localStorage.getItem("palette")||"indigo"}catch(e){}</script></head><body class="public-body">';
}

function public_render_header(array $config, string $active=''): void
{
    echo '<header class="public-topbar"><a class="public-logo" href="'.e(public_home_url()).'"><span class="brand-mark small">◆</span><b>'.e($config['app_name']??'دفتر من').'</b></a><nav><a class="'.($active==='projects'?'active':'').'" href="'.e(public_collection_url('project')).'">پروژه‌ها</a><a class="'.($active==='links'?'active':'').'" href="'.e(public_collection_url('link')).'">پیوندها</a><a class="'.($active==='notes'?'active':'').'" href="'.e(public_collection_url('note')).'">یادداشت‌ها</a><a class="'.($active==='files'?'active':'').'" href="'.e(app_base_url()).'/files">فایل‌ها</a></nav><div class="public-nav-actions"><button class="icon-btn theme-toggle" type="button" data-theme-toggle title="روشن / تیره">◐</button></div></header>';
}
function public_render_end(): never
{
    $v=e(trim((string)@file_get_contents(__DIR__.'/../VERSION')) ?: '1');
    echo '<script>window.CSRF="'.e(csrf_token()).'";window.APP_BASE="'.e(app_base_url()).'";</script><script src="'.e(app_base_url()).'/assets/js/app.js?v='.$v.'"></script><script>if("serviceWorker" in navigator){navigator.serviceWorker.register("'.e(app_base_url()).'/sw.js").catch(()=>{});}</script></body></html>';
    exit;
}

function public_all_items(PDO $db, string $type, int $limit=2500): array
{
    $map=public_entity_tables(); if(!isset($map[$type])) return [];
    $table=$map[$type];
    $arch=in_array($type,['note','checklist','project'],true)?' AND e.is_archived=0':'';
    $sql='SELECT e.*,pl.public_slug listing_slug,pl.is_public listing_is_public,pl.show_on_home listing_show_on_home,pl.allow_feedback listing_allow_feedback,pl.updated_at public_updated_at FROM '.$table.' e LEFT JOIN public_listings pl ON pl.entity_type=? AND pl.entity_id=e.id AND pl.user_id=e.user_id WHERE 1=1'.$arch.' ORDER BY e.updated_at DESC LIMIT '.max(1,min(3000,$limit));
    $q=$db->prepare($sql);$q->execute([$type]);$out=[];$cache=[];
    foreach($q->fetchAll() as $r){
        $uid=(int)$r['user_id'];
        if(!isset($cache[$uid])) $cache[$uid]=[public_section_settings_row($db,$uid,$type),public_section_selected_categories($db,$uid,$type)];
        [$settings,$selected]=$cache[$uid];
        $individual=(int)($r['listing_is_public']??0)===1;
        if(!$individual && !public_section_allows_row($db,$type,$r,$settings,$selected)) continue;
        $r['public_slug']=$r['listing_slug'] ?: public_auto_slug($type,(int)$r['id']);
        $r['allow_feedback']=(int)($r['listing_allow_feedback']??0);
        $r['_category']=public_row_category($db,$type,$r);
        $out[]=$r;
    }
    return $out;
}

function public_home_items(PDO $db, string $type, int $limit=6): array
{
    $rows=public_all_items($db,$type,3000);$out=[];$settingsCache=[];$categoryCache=[];
    foreach($rows as $r){
        $uid=(int)$r['user_id'];
        $settingsCache[$uid] ??= public_section_settings_row($db,$uid,$type);
        $categoryCache[$uid] ??= public_section_selected_categories($db,$uid,$type);
        $sectionShow=(int)($settingsCache[$uid]['show_on_home']??0)===1 && public_section_allows_row($db,$type,$r,$settingsCache[$uid],$categoryCache[$uid]);
        $individualShow=(int)($r['listing_show_on_home']??0)===1;
        if($sectionShow||$individualShow)$out[]=$r;
        if(count($out)>=$limit)break;
    }
    return $out;
}
function project_stage_comments_enabled(array $project,array $stage): bool
{
    if(array_key_exists('allow_comments',$stage) && $stage['allow_comments']!==null && $stage['allow_comments']!=='') return (int)$stage['allow_comments']===1;
    return (int)($project['allow_stage_comments']??0)===1;
}

function render_public_stage_comments(PDO $db,array $project,array $stage,string $source,string $ref): string
{
    $enabled=project_stage_comments_enabled($project,$stage);
    $q=$db->prepare("SELECT * FROM project_stage_comments WHERE stage_id=? AND status='approved' ORDER BY id");$q->execute([(int)$stage['id']]);$rows=$q->fetchAll();
    if(!$enabled && !$rows) return '';
    $h='<section class="stage-comments"><header><b>نظرات</b></header>';
    foreach($rows as $r)$h.='<article><div><b>'.e($r['sender_name']?:'بازدیدکننده').'</b><time>'.e(fa_date($r['created_at'])).'</time></div><p>'.nl2br(e($r['message'])).'</p></article>';
    if($enabled){
        $hidden=$source==='share'?'<input type="hidden" name="share_token" value="'.e($ref).'">':'<input type="hidden" name="public_slug" value="'.e($ref).'">';
        $h.='<details><summary>ثبت نظر</summary><form method="post" class="stage-comment-form">'.csrf_field().'<input type="hidden" name="action" value="submit_stage_comment"><input type="hidden" name="stage_id" value="'.(int)$stage['id'].'">'.$hidden.'<div class="field-grid"><label>نام <small>اختیاری</small><input name="sender_name" maxlength="80"></label><label>راه ارتباطی <small>اختیاری</small><input name="contact" maxlength="160"></label></div><label>نظر<textarea name="message" rows="3" minlength="2" maxlength="2500" required></textarea></label><input class="feedback-hp" name="website" tabindex="-1" autocomplete="off"><button class="btn mini primary">ارسال برای تأیید</button></form></details>';
    }
    return $h.'</section>';
}

function render_public_files(PDO $db,array $config): never
{
    public_render_head('فایل‌ها',$config);public_render_header($config,'files');$q=trim((string)($_GET['q']??''));$type=trim((string)($_GET['type']??''));
    $rows=[];
    $u=$db->query("SELECT uf.*, 'library' source, '' project_title FROM user_files uf WHERE uf.visibility='public' AND uf.show_in_public_files=1 ORDER BY uf.created_at DESC");foreach($u?:[] as $r)$rows[]=$r;
    $pf=$db->query("SELECT pf.*, 'project' source,p.title project_title FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.visibility='public' AND pf.show_in_public_files=1 ORDER BY pf.created_at DESC");foreach($pf?:[] as $r)$rows[]=$r;
    $rows=array_values(array_filter($rows,function($r)use($q,$type){$cat=file_category_from_ext((string)$r['file_ext']);if($type!==''&&$cat!==$type)return false;if($q!==''&&!str_contains(text_lower((string)$r['original_name'].' '.(string)$r['note'].' '.(string)($r['project_title']??'')),text_lower($q)))return false;return true;}));
    $manualAll=public_manual_files($config);$manual=array_values(array_filter($manualAll,function($r)use($q,$type){if($type!==''&&($r['category']??'')!==$type)return false;if($q!==''&&!str_contains(text_lower((string)($r['relative']??'').' '.(string)($r['topic']??'').' '.(string)($r['device']??'')),text_lower($q)))return false;return true;}));$cats=[];foreach($rows as$r)$cats[file_category_from_ext((string)$r['file_ext'])]=1;foreach($manualAll as$r)$cats[$r['category']]=1;
    echo '<main class="public-list-shell public-files-shell"><div class="public-list-head"><a class="back" href="'.e(public_home_url()).'">→ صفحه اصلی</a><p class="eyebrow">Public Files</p><h1>فایل‌ها</h1><p class="muted">فایل‌هایی که برای انتشار انتخاب شده‌اند و فایل‌های عمومی پوشه files.</p></div><form class="public-search" method="get" action="'.e(app_base_url()).'/files"><span>⌕</span><input name="q" value="'.e($q).'" placeholder="جست‌وجوی فایل…"><select name="type"><option value="">همه نوع‌ها</option>';foreach(array_keys($cats) as$c)echo '<option value="'.e($c).'" '.($type===$c?'selected':'').'>'.e($c).'</option>';echo '</select><button class="btn primary">جست‌وجو</button></form><section class="public-file-grid">';
    if(!$rows)echo '<div class="public-empty-state wide"><span>◇</span><h3>فایل انتخابی عمومی وجود ندارد</h3></div>';
    foreach($rows as$r){$url=app_base_url().'/file/'.rawurlencode((string)$r['share_token']);echo '<a class="public-file-card" href="'.e($url).'"><span class="file-icon large">'.e(managed_file_icon((string)$r['file_ext'])).'</span><div><b>'.e($r['original_name']).'</b><small>'.e(file_category_from_ext((string)$r['file_ext'])).' · '.e(format_bytes((int)$r['file_size'])).(!empty($r['project_title'])?' · '.e($r['project_title']):'').'</small></div><em>⇩</em></a>';}
    echo '</section><section class="manual-public-files"><div class="public-section-title"><div><p class="eyebrow">files/</p><h2>فایل‌های عمومی دستی</h2><p class="muted">هر فایلی که مستقیم در پوشه عمومی files قرار بگیرد، اینجا همیشه عمومی نمایش داده می‌شود.</p></div></div>';
    $groups=[];foreach($manual as$r)$groups[$r['device']][$r['topic']][]=$r;if(!$groups)echo '<div class="public-empty-state"><h3>پوشه files خالی است</h3></div>';foreach($groups as$device=>$topicGroups){echo '<div class="manual-file-group device-group"><header><b>'.e($device).'</b><small>'.fa_digits(array_sum(array_map('count',$topicGroups))).' فایل</small></header>';foreach($topicGroups as$topic=>$items){echo '<div class="manual-topic-public"><h3>'.e($topic).'</h3><div>';foreach($items as$f){$url=app_base_url().'/public-file.php?manual='.rawurlencode((string)$f['relative']);echo '<a href="'.e($url).'" class="manual-file-row"><span>'.e($f['name']).'</span><small>'.e(strtoupper((string)$f['ext'])).' · '.e(format_bytes((int)$f['size'])).' · '.e($f['relative']).'</small><em>⇩</em></a>';}echo '</div></div>';}echo '</div>';}
    echo '</section></main>';public_render_end();
}

function render_public_home(PDO $db,array $config): never
{
    $projects=public_home_items($db,'project');$links=public_home_items($db,'link');$notes=public_home_items($db,'note');
    public_render_head('خانه',$config);public_render_header($config,'home');
    echo '<main class="public-home public-home-v2"><section class="public-hero public-hero-minimal"><div class="public-hero-copy"><span class="hero-kicker"><i></i> PUBLIC WORKSPACE</span><h1>پروژه‌ها، یادداشت‌ها و پیوندهای منتخب.</h1><p>بخش عمومیِ ساده و مرتب؛ فقط چیزهایی که برای انتشار انتخاب شده‌اند.</p><div class="hero-actions"><a class="btn primary" href="#public-content">مشاهده محتوا ←</a></div></div><div class="code-scene code-scene-minimal" aria-hidden="true"><div class="code-window"><div class="code-window-head"><i></i><i></i><i></i><span>workspace.php</span></div><pre><span class="code-muted">01</span> public: <strong>true</strong>
<span class="code-muted">02</span> noise: <strong>false</strong>
<span class="code-muted">03</span> focus: <strong>content</strong>
<span class="code-muted">04</span> <span data-code-typing>open(bookmark);</span><i class="code-cursor"></i></pre></div></div></section>';
    $has=$projects||$links||$notes;
    echo '<section id="public-content" class="public-content-section"><div class="public-section-title"><div><p class="eyebrow">Public</p><h2>مطالب عمومی</h2></div></div>';
    if(!$has){echo '<div class="public-empty-state"><span>◇</span><h3>هنوز چیزی عمومی نشده است</h3></div>';}
    else{
        echo '<div class="public-columns">';
        if($projects){echo '<section class="public-column project-column"><header><span class="column-icon emerald">▣</span><div><h3>پروژه‌ها</h3><small>'.fa_digits(count($projects)).' مورد</small></div><a href="'.e(public_collection_url('project')).'">همه ←</a></header><div class="public-column-list">';foreach($projects as $p){[$d,$t,$pct]=project_progress($db,(int)$p['id']);echo '<a class="public-mini-card" href="'.e(public_item_url('project',$p['public_slug'])).'"><div><b>'.e($p['title']).'</b><small>'.e(project_type_label($p['project_type']??'other')).' · '.fa_digits($pct).'٪</small></div><span>←</span></a>';}echo '</div></section>';}
        if($links){echo '<section class="public-column link-column"><header><span class="column-icon amber">↗</span><div><h3>پیوندها</h3><small>'.fa_digits(count($links)).' مورد</small></div><a href="'.e(public_collection_url('link')).'">همه ←</a></header><div class="public-column-list">';foreach($links as $l){$host=(string)(parse_url($l['url'],PHP_URL_HOST)?:$l['url']);echo '<a class="public-mini-card external" href="'.e($l['url']).'" target="_blank" rel="noopener noreferrer"><div><b>'.e($l['title']).'</b><small>'.e($host).'</small></div><span>↗</span></a>';}echo '</div></section>';}
        if($notes){echo '<section class="public-column note-column"><header><span class="column-icon indigo">✎</span><div><h3>یادداشت‌ها</h3><small>'.fa_digits(count($notes)).' مورد</small></div><a href="'.e(public_collection_url('note')).'">همه ←</a></header><div class="public-column-list">';foreach($notes as $n){$excerpt=text_substr(note_plain_text((string)$n['body']),0,70);echo '<a class="public-mini-card" href="'.e(public_item_url('note',$n['public_slug'])).'"><div><b>'.e($n['title']).'</b><small>'.e($excerpt?:'بدون توضیح').'</small></div><span>←</span></a>';}echo '</div></section>';}
        echo '</div>';
    }
    echo '</section><footer class="public-site-footer"><span>◆ '.e($config['app_name']??'دفتر من').'</span></footer></main>';
    public_render_end();
}

function render_public_collection(PDO $db,array $config,string $type): never
{
    $rows=public_all_items($db,$type);$labels=public_entity_labels();$label=$labels[$type]??'محتوا';
    $filter=trim((string)($_GET['category']??''));$search=trim((string)($_GET['q']??''));$categories=[];$suggestOwner=(int)($rows[0]['user_id']??0);
    foreach($rows as $r){$cat=(string)($r['_category']??public_row_category($db,$type,$r));$categories[$cat]=($categories[$cat]??0)+1;}
    ksort($categories,SORT_NATURAL|SORT_FLAG_CASE);
    if($filter!=='') $rows=array_values(array_filter($rows,static fn($r)=>(string)($r['_category']??'')===$filter));
    if($search!==''){$needle=text_lower($search);$rows=array_values(array_filter($rows,static function($r)use($type,$needle){$hay=$type==='link'?implode(' ',[(string)($r['title']??''),(string)($r['url']??''),(string)($r['description']??''),(string)($r['folder']??'')]):implode(' ',[(string)($r['title']??''),(string)($r['description']??''),(string)($r['body']??''),(string)($r['category']??'')]);return str_contains(text_lower($hay),$needle);}));}
    public_render_head($label.'های عمومی',$config);public_render_header($config,$type==='project'?'projects':($type==='link'?'links':'notes'));
    echo '<main class="public-list-shell public-list-v2"><div class="public-list-head"><a class="back" href="'.e(public_home_url()).'">→ صفحه اصلی</a><p class="eyebrow">Public Library</p><h1>'.$label.'های عمومی</h1></div>';
    echo '<form class="public-search" method="get" action="'.e($type==='link'?public_collection_url('link'):'index.php').'">'.($type!=='link'?'<input type="hidden" name="page" value="'.e($type==='project'?'public-projects':'public-notes').'">':'').'<span>⌕</span><input name="q" value="'.e($search).'" placeholder="جست‌وجو در '.$label.'ها…"><button class="btn primary">جست‌وجو</button>'.($search!==''?'<a class="btn ghost" href="'.e(public_collection_url($type)).'">پاک‌کردن</a>':'').'</form>';
    if($categories){echo '<section class="public-category-block"><div class="public-category-heading"><b>'.($type==='link'?'پوشه‌ها و دسته‌ها':'دسته‌ها').'</b><small>برای فیلتر سریع انتخاب کن</small></div><div class="public-category-filter public-category-cards"><a class="'.($filter===''?'active':'').'" href="'.e(public_collection_url($type).($search!==''?'?q='.rawurlencode($search):'')).'"><span>همه</span><small>'.fa_digits(array_sum($categories)).'</small></a>';foreach($categories as $cat=>$count){$sep=str_contains(public_collection_url($type),'?')?'&':'?';$href=public_collection_url($type).$sep.'category='.rawurlencode($cat).($search!==''?'&q='.rawurlencode($search):'');echo '<a class="'.($filter===$cat?'active':'').'" href="'.e($href).'"><span>'.e($cat).'</span><small>'.fa_digits($count).'</small></a>';}echo '</div></section>';}
    if($type==='link'){
        $owner=$suggestOwner;if(!$owner){$qOwner=$db->query("SELECT user_id FROM public_section_settings WHERE entity_type='link' ORDER BY id LIMIT 1");$owner=(int)$qOwner->fetchColumn();}if(!$owner){$qOwner=$db->query("SELECT id FROM users ORDER BY id LIMIT 1");$owner=(int)$qOwner->fetchColumn();}
        if($owner){echo '<details class="public-suggest panel" data-public-link-suggest><summary><span>＋ پیشنهاد یک پیوند</span><small>عنوان و مشخصات سایت را خودکار دریافت کن</small></summary><div><form method="post" action="'.e(app_base_url()).'/index.php?page=public-links" class="stack smart-public-link-form">'.csrf_field().'<input type="hidden" name="action" value="submit_public_link_suggestion"><input type="hidden" name="owner_user_id" value="'.$owner.'"><label>آدرس سایت<div class="smart-url-row"><input name="url" type="url" required placeholder="https://example.com"><button type="button" class="btn ghost" data-public-fetch-link-meta>✦ دریافت اطلاعات</button></div><small class="muted" data-public-meta-status>بعد از دریافت، همه فیلدها قابل تغییر هستند.</small></label><label>عنوان<input name="title" required></label><div class="field-grid"><label>نوع<input name="link_type" value="website"></label><label>پوشه پیشنهادی<input name="folder"></label><label class="span-2">برچسب‌ها<input name="tags"></label></div><label>توضیح<textarea name="description" rows="3"></textarea></label><input type="hidden" name="favicon_url"><div class="field-grid"><label>نام شما <small>اختیاری</small><input name="sender_name"></label><label>راه ارتباطی <small>اختیاری</small><input name="contact"></label></div><label class="hp-field">Website<input name="website" tabindex="-1" autocomplete="off"></label><button class="btn primary">ارسال برای بررسی</button></form></div></details>';}
    }
    echo '<div class="public-library-grid">';
    if(!$rows)echo '<div class="public-empty-state wide"><span>◇</span><h3>موردی پیدا نشد</h3></div>';
    if($type==='project')foreach($rows as$p){[$d,$t,$pct]=project_progress($db,(int)$p['id']);echo '<a class="public-library-card project" href="'.e(public_item_url('project',$p['public_slug'])).'"><span class="column-icon emerald">'.e(project_type_icon($p['project_type']??'other')).'</span><div><small>'.e($p['_category']??'عمومی').' · '.e(project_type_label($p['project_type']??'other')).'</small><h2>'.e($p['title']).'</h2><p>'.e(text_substr($p['description']?:'بدون توضیح',0,150)).'</p><div class="progress-bar"><i style="width:'.$pct.'%"></i></div><footer><span>'.fa_digits($d).' / '.fa_digits($t).' مرحله</span><b>'.fa_digits($pct).'٪</b></footer></div></a>';}
    if($type==='note')foreach($rows as$n){echo '<a class="public-library-card note" href="'.e(public_item_url('note',$n['public_slug'])).'"><span class="column-icon indigo">✎</span><div><small>'.e($n['_category']??'عمومی').' · '.e(fa_digits(jalali_date_only($n['updated_at']))).'</small><h2>'.e($n['title']).'</h2><p>'.e(text_substr(note_plain_text((string)$n['body']),0,190)?:'بدون متن').'</p><footer><span>مطالعه یادداشت</span><b>←</b></footer></div></a>';}
    if($type==='link')foreach($rows as$l){$types=link_types($db,(int)$l['user_id']);$m=$types[$l['link_type']]??['سایت','◎'];$host=(string)(parse_url($l['url'],PHP_URL_HOST)?:$l['url']);echo '<a class="public-library-card link" id="link-'.$l['id'].'" href="'.e($l['url']).'" target="_blank" rel="noopener noreferrer"><span class="column-icon amber">'.e($m[1]).'</span><div><small>'.e($l['_category']??$m[0]).' · '.e($m[0]).'</small><h2>'.e($l['title']).'</h2><p>'.e($l['description']?:$host).'</p><footer><span class="ltr-url">'.e($host).'</span><b>↗</b></footer></div></a>';}
    echo '</div></main>';public_render_end();
}

function render_public_item(PDO $db,array $config,string $type,string $slug): never
{
    if(!in_array($type,['project','note','checklist','link'],true)||$slug===''){http_response_code(404);public_render_head('یافت نشد',$config);public_render_header($config);echo '<main class="public-list-shell"><div class="public-empty-state"><h1>صفحه پیدا نشد</h1></div></main>';public_render_end();}
    $q=$db->prepare('SELECT * FROM public_listings WHERE entity_type=? AND public_slug=? LIMIT 1');$q->execute([$type,$slug]);$listing=$q->fetch();$entity=null;$shareOnly=false;$shareForSlug=null;
    if($listing){
        $entity=public_entity_row($db,$type,(int)$listing['entity_id'],(int)$listing['user_id']);
        if($entity && (int)$listing['is_public']!==1 && !public_section_allows_row($db,$type,$entity)){
            // A friendly project slug can stay reachable while the project is in
            // «share with link» mode, without listing it in public collections.
            if($type==='project'){
                $sq=$db->prepare("SELECT * FROM public_shares WHERE user_id=? AND entity_type='project' AND entity_id=? AND is_active=1 LIMIT 1");
                $sq->execute([(int)$listing['user_id'],(int)$listing['entity_id']]);$shareForSlug=$sq->fetch();
                if($shareForSlug && (empty($shareForSlug['expires_at']) || strtotime((string)$shareForSlug['expires_at'])>=time())) $shareOnly=true;
                else $entity=null;
            } else $entity=null;
        }
    }
    if(!$entity && preg_match('/^'.preg_quote($type,'/').'-(\d+)$/',$slug,$m)){
        $map=public_entity_tables();$qq=$db->prepare('SELECT * FROM '.$map[$type].' WHERE id=? LIMIT 1');$qq->execute([(int)$m[1]]);$candidate=$qq->fetch();
        if($candidate && public_section_allows_row($db,$type,$candidate)){$entity=$candidate;$listing=['entity_id'=>$candidate['id'],'user_id'=>$candidate['user_id'],'allow_feedback'=>0,'public_slug'=>$slug];}
    }
    if(!$entity){http_response_code(404);public_render_head('یافت نشد',$config);public_render_header($config);echo '<main class="public-list-shell"><div class="public-empty-state"><h1>این صفحه عمومی نیست</h1><p>ممکن است خصوصی یا از انتشار خارج شده باشد.</p></div></main>';public_render_end();}
    if($type==='link'){redirect((string)$entity['url']);}
    public_render_head((string)$entity['title'],$config,$shareOnly);public_render_header($config,$type==='project'?'projects':($type==='note'?'notes':''));
    $flash=take_flash();
    echo '<main class="public-item-shell"><article class="public-content-card">'.($flash?'<div class="flash '.e($flash['type']).'">'.e($flash['message']).'</div>':'').'<a class="back" href="'.e($type==='project'?public_collection_url('project'):($type==='note'?public_collection_url('note'):public_home_url())).'">→ بازگشت</a>';
    if($type==='note'){
        echo '<p class="eyebrow">یادداشت عمومی · '.e($entity['category']??'عمومی').'</p><h1>'.e($entity['title']).'</h1><div class="public-meta">ثبت '.e(fa_date($entity['created_at'])).' · آخرین ویرایش '.e(fa_date($entity['updated_at'])).'</div><div class="public-note-body">'.note_body_html((string)$entity['body']).'</div>'.render_entity_media_public($db,'note',(int)$entity['id'],false);
        $nmq=$db->prepare('SELECT nm.*,uf.original_name,uf.file_ext,uf.visibility,uf.share_token FROM note_media nm LEFT JOIN user_files uf ON uf.id=nm.user_file_id WHERE nm.note_id=? ORDER BY nm.position,nm.id');$nmq->execute([(int)$entity['id']]);$nmedia=$nmq->fetchAll();if($nmedia){echo '<section class="public-note-media">';foreach($nmedia as$mm){$name=$mm['user_file_id']?($mm['original_name']??'فایل'):$mm['public_filename'];$src='';if($mm['user_file_id']){if(in_array($mm['visibility']??'private',['share','public'],true)&&!empty($mm['share_token']))$src=app_base_url().'/public-file.php?token='.rawurlencode((string)$mm['share_token']).'&inline=1';}else $src=app_base_url().'/public-file.php?manual='.rawurlencode((string)$mm['public_filename']).'&inline=1';if($src==='')continue;echo '<article class="public-note-media-item">';if($mm['media_type']==='image')echo '<img src="'.e($src).'" alt="'.e($name).'">';elseif($mm['media_type']==='audio')echo '<audio controls preload="metadata" src="'.e($src).'"></audio>';elseif($mm['media_type']==='video')echo '<video controls preload="metadata" src="'.e($src).'"></video>';if($mm['caption'])echo '<p>'.e($mm['caption']).'</p>';echo '</article>'; }echo '</section>'; }
    } elseif($type==='checklist'){
        [$d,$t,$pct]=checklist_progress($db,(int)$entity['id']);echo '<p class="eyebrow">چک‌لیست عمومی</p><h1>'.e($entity['title']).'</h1>'.($entity['description']?'<p class="public-lead">'.nl2br(e($entity['description'])).'</p>':'').'<div class="public-project-progress"><strong>'.$pct.'٪</strong><span>'.$d.' از '.$t.' انجام شده</span></div><div class="progress-bar large"><i style="width:'.$pct.'%"></i></div><div class="public-checklist">'.render_entity_media_public($db,'checklist',(int)$entity['id'],false);$iq=$db->prepare('SELECT * FROM checklist_items WHERE checklist_id=? ORDER BY COALESCE(parent_item_id,0),position,id');$iq->execute([$entity['id']]);$pubItems=checklist_item_tree_rows($iq->fetchAll());foreach($pubItems as$i){$depth=(int)($i['_stage_depth']??0);$num=(string)($i['_stage_number']??'1');echo '<div class="public-task '.($i['is_done']?'done':'').'" style="--check-depth:'.$depth.'"><span class="public-check">'.($i['is_done']?'✓':'').'</span><div><b>'.fa_digits($num).' · '.e($i['content']).'</b>'.(!empty($i['description'])?'<p>'.nl2br(e($i['description'])).'</p>':'').'<small>ثبت '.e(fa_date($i['created_at'])).($i['completed_at']?' · انجام '.e(fa_date($i['completed_at'])):'').'</small>'.render_entity_media_public($db,'checklist_item',(int)$i['id'],false).'</div></div>';};echo '</div>';
    } elseif($type==='project'){
        [$d,$t,$pct]=project_progress($db,(int)$entity['id']);
        $status=['planning'=>'در برنامه‌ریزی','active'=>'در حال انجام','paused'=>'متوقف','maintenance'=>'پشتیبانی','done'=>'تکمیل'][$entity['status']]??$entity['status'];
        $projectUrl=trim((string)($entity['project_url']??''));
        echo '<p class="eyebrow">پروژه عمومی · '.e($entity['category']??'عمومی').'</p>';
        echo '<div class="public-project-hero'.($projectUrl!==''?' has-preview':'').'">';
        echo '<div class="public-project-summary"><div class="title-with-type"><span class="project-type-icon">'.e(project_type_icon($entity['project_type']??'other')).'</span><div><h1>'.e($entity['title']).'</h1><p class="muted">'.e(project_type_label($entity['project_type']??'other')).' · '.e($status).'</p></div></div>'.($entity['description']?'<p class="public-lead">'.nl2br(e($entity['description'])).'</p>':'');
        if($projectUrl!=='') echo '<a class="btn ghost public-project-url" href="'.e($projectUrl).'" target="_blank" rel="noopener noreferrer">↗ مشاهده سایت / پروژه</a>';
        echo '</div>';
        if($projectUrl!==''){
            echo '<div class="public-site-preview"><div class="site-preview-toolbar"><span>پیش‌نمایش سایت</span><a href="'.e($projectUrl).'" target="_blank" rel="noopener noreferrer" aria-label="باز کردن سایت در تب جدید">↗</a></div><div class="site-preview-frame"><div class="site-preview-fallback"><span>◇</span><b>پیش‌نمایش سایت</b><small>'.e(parse_url($projectUrl,PHP_URL_HOST)?:$projectUrl).'</small></div><iframe src="'.e($projectUrl).'" title="پیش‌نمایش '.e($entity['title']).'" loading="lazy" referrerpolicy="no-referrer"></iframe></div></div>';
        }
        echo '</div>';
        echo '<div class="public-project-progress"><strong>'.fa_digits($pct).'٪</strong><span>'.fa_digits($d).' از '.fa_digits($t).' مرحله</span></div><div class="progress-bar large"><i style="width:'.$pct.'%"></i></div>'.render_public_project_supplements($db,(int)$entity['id'],null).'<div class="public-stages">';
        $sq=$db->prepare('SELECT * FROM project_stages WHERE project_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$sq->execute([$entity['id']]);$publicStages=project_stage_tree_rows($sq->fetchAll());foreach($publicStages as$st){$n=(string)($st['_stage_number']??'1');$depth=(int)($st['_stage_depth']??0);echo '<div class="public-stage '.($depth>0?'child-stage ':'').($st['is_done']?'done':'pending').'" tabindex="0" style="--stage-depth:'.$depth.'"><span>'.fa_digits($n).'</span><div><b>'.e($st['title']).'</b>'.($st['description']?'<p>'.nl2br(e($st['description'])).'</p>':'').(!empty($st['completed_at'])?'<small class="public-completion-time">انجام: '.e(fa_digits(fa_date($st['completed_at']))).'</small>':'').render_entity_media_public($db,'project_stage',(int)$st['id'],false).render_public_project_supplements($db,(int)$entity['id'],(int)$st['id']).render_public_stage_notes($db,(int)$st['id']).render_public_stage_subitems($db,(int)$st['id'],$n,false).render_public_stage_comments($db,$entity,$st,'public',$slug).'</div><em class="stage-state-mark">'.($st['is_done']?'✓':'').'</em><small class="stage-state-hint '.($st['is_done']?'is-done':'is-pending').'">'.($st['is_done']?'این مرحله انجام شده است':'این مرحله انجام نشده است').'</small></div>';}echo '</div>';
    }
    $feedbackAllowed=$shareOnly ? ((int)($shareForSlug['allow_feedback']??0)===1) : ((int)($listing['allow_feedback']??0)===1);
    echo public_feedback_form('public',$slug,$type,$feedbackAllowed).'</article></main>';
    public_render_end();
}

function render_public_listing_panel(PDO $db,int $uid,string $type,int $entityId,string $label='این مورد'): void
{
    $listing=public_listing_row($db,$uid,$type,$entityId);$active=$listing&&(int)$listing['is_public']===1;
    $showHome=$listing&&(int)$listing['show_on_home']===1;$allow=$listing&&(int)$listing['allow_feedback']===1;
    $entity=public_entity_row($db,$type,$entityId,$uid);if(!$entity)return;$title=(string)($entity['title']??'');
    echo '<details class="panel collapsible-panel public-publish-panel" data-collapse-key="public-'.$type.'-'.$entityId.'"><summary class="collapse-summary"><div><h3>انتشار عمومی</h3><p class="muted">جدا از لینک اشتراکی؛ فقط اگر بخواهی در بخش عمومی سایت دیده می‌شود.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content">';
    echo '<div class="publish-status-row"><span class="share-status '.($active?'active':'private').'">● '.($active?'عمومی':'خصوصی').'</span>'.($active?'<a class="btn mini ghost" target="_blank" rel="noopener noreferrer" href="'.e($type==='link'?public_collection_url('link').'#link-'.$entityId:public_item_url($type,(string)$listing['public_slug'])).'">↗ مشاهده عمومی</a>':'').'</div>';
    echo '<form method="post" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="public_listing_save"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$entityId.'"><label>آدرس خوانا <small class="muted">اختیاری</small><input name="public_slug" value="'.e($listing['public_slug']??'').'" placeholder="'.e(public_slugify($title)).'"></label><label class="check-line"><input type="checkbox" name="is_public" value="1" '.($active?'checked':'').'> انتشار در بخش عمومی</label>';
    if(in_array($type,['project','note','link'],true))echo '<label class="check-line"><input type="checkbox" name="show_on_home" value="1" '.($showHome?'checked':'').'> نمایش در سه ستون صفحه اصلی</label>';
    if($type!=='link') echo '<label class="check-line"><input type="checkbox" name="allow_feedback" value="1" '.($allow?'checked':'').'> اجازه ارسال پیشنهاد / بازخورد</label>';
    echo '<button class="btn primary">ذخیره وضعیت انتشار</button></form><p class="muted mini-copy">لینک اشتراکی تصادفی و انتشار عمومی مستقل‌اند. فعال‌کردن یکی، دیگری را خودکار فعال نمی‌کند.</p></div></details>';
}

function render_feedback_center(PDO $db,int $uid): void
{
    $q=$db->prepare('SELECT * FROM public_feedback WHERE user_id=? ORDER BY CASE status WHEN "new" THEN 0 ELSE 1 END,id DESC LIMIT 300');$q->execute([$uid]);$rows=$q->fetchAll();
    $lq=$db->prepare('SELECT * FROM public_link_suggestions WHERE user_id=? ORDER BY CASE status WHEN "new" THEN 0 ELSE 1 END,id DESC LIMIT 300');$lq->execute([$uid]);$linkRows=$lq->fetchAll();
    $labels=public_entity_labels();
    echo '<div class="page-head compact"><div><p class="eyebrow">Feedback</p><h1>پیشنهادهای دریافتی</h1><p class="muted">پیشنهادها هیچ‌وقت مستقیم محتوای اصلی را ویرایش نمی‌کنند.</p></div></div>';
    if($linkRows){echo '<section class="feedback-link-section"><div class="section-head"><h2>پیوندهای پیشنهادی</h2><span class="badge">'.fa_digits(count($linkRows)).'</span></div><div class="feedback-admin-list">';foreach($linkRows as$r){$status=['new'=>'جدید','reviewed'=>'بررسی‌شده','approved'=>'تأییدشده','rejected'=>'ردشده'][$r['status']]??$r['status'];echo '<article class="panel feedback-admin-card '.($r['status']==='new'?'is-new':'').'"><header><div><span class="badge">پیوند</span><h3>'.e($r['title']).'</h3></div><span class="feedback-status">'.e($status).'</span></header><a href="'.e($r['url']).'" target="_blank" rel="noopener noreferrer" class="ltr-url">'.e($r['url']).'</a><p>'.e($r['description']).'</p><div class="feedback-meta"><span>'.e($r['sender_name']?:'ناشناس').'</span><span>'.e(fa_digits(fa_date($r['created_at']))).'</span>'.($r['folder']?'<span>'.e($r['folder']).'</span>':'').'</div><div class="feedback-actions">'.($r['status']!=='approved'?'<form method="post">'.csrf_field().'<input type="hidden" name="action" value="link_suggestion_approve"><input type="hidden" name="suggestion_id" value="'.$r['id'].'"><button class="btn mini primary">تأیید و ثبت</button></form>':'').'<form method="post">'.csrf_field().'<input type="hidden" name="action" value="link_suggestion_status"><input type="hidden" name="suggestion_id" value="'.$r['id'].'"><select name="status"><option value="new">جدید</option><option value="reviewed">بررسی‌شده</option><option value="rejected">رد</option></select><button class="btn mini ghost">ذخیره</button></form><form method="post" onsubmit="return confirm(\'حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="link_suggestion_delete"><input type="hidden" name="suggestion_id" value="'.$r['id'].'"><button class="btn mini danger">حذف</button></form></div></article>';}echo '</div></section>';}
    echo '<div class="feedback-admin-list">';
    if(!$rows)echo '<div class="empty wide">هنوز پیشنهادی دریافت نشده است.</div>';
    foreach($rows as$r){$status=['new'=>'جدید','reviewed'=>'بررسی‌شده','approved'=>'تأیید','rejected'=>'رد','applied'=>'اعمال‌شده'][$r['status']]??$r['status'];$entity=public_entity_row($db,(string)$r['entity_type'],(int)$r['entity_id'],$uid);echo '<article class="panel feedback-admin-card '.($r['status']==='new'?'is-new':'').'"><header><div><span class="badge">'.e($labels[$r['entity_type']]??$r['entity_type']).'</span><h3>'.e($entity['title']??'مورد حذف‌شده').'</h3></div><span class="feedback-status">'.e($status).'</span></header><p>'.nl2br(e($r['message'])).'</p><div class="feedback-meta"><span>'.e($r['sender_name']?:'ناشناس').'</span>'.($r['contact']?'<span>'.e($r['contact']).'</span>':'').'<span>'.e(fa_date($r['created_at'])).'</span>'.($r['related_url']?'<a href="'.e($r['related_url']).'" target="_blank" rel="noopener noreferrer">↗ لینک مرتبط</a>':'').'</div><div class="feedback-actions"><button type="button" class="btn mini copy-direct" data-copy-value="'.e($r['message']).'">⧉ کپی پیشنهاد</button><form method="post">'.csrf_field().'<input type="hidden" name="action" value="feedback_status"><input type="hidden" name="feedback_id" value="'.$r['id'].'"><select name="status"><option value="new" '.($r['status']==='new'?'selected':'').'>جدید</option><option value="reviewed" '.($r['status']==='reviewed'?'selected':'').'>بررسی‌شده</option><option value="approved" '.($r['status']==='approved'?'selected':'').'>تأیید</option><option value="rejected" '.($r['status']==='rejected'?'selected':'').'>رد</option><option value="applied" '.($r['status']==='applied'?'selected':'').'>اعمال‌شده</option></select><button class="btn mini ghost">ذخیره</button></form><form method="post" onsubmit="return confirm(\'پیشنهاد حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="feedback_delete"><input type="hidden" name="feedback_id" value="'.$r['id'].'"><button class="btn mini danger">حذف</button></form></div></article>';}
    echo '</div>';
}

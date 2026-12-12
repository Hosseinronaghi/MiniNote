<?php
function studio_editor_header(string $title,string $back): void {
    echo '<div class="page-head studio-editor-head"><div><a class="back" href="'.e($back).'">→ بازگشت به فهرست</a><p class="mn-eyebrow"><span></span> استودیوی محتوا</p><h1>'.e($title).'</h1></div><a class="btn" href="'.e(url('compose')).'">محتوای جدید</a></div>';
}
function studio_compose(PDO $db,int $uid): void {
    $choices=[];
    if(module_user_can($db,$uid,'notes','create'))$choices[]=['note','یادداشت','متن، تیتر، فهرست و پیوست',url('note'),'i-note'];
    if(module_user_can($db,$uid,'files','create')){
        $choices[]=['audio','صدا','بارگذاری فایل صوتی یا افزودن لینک',url('media-library',['new'=>1,'kind'=>'audio']),'i-mic'];
        $choices[]=['video','ویدیو','بارگذاری، لینک مستقیم یا سرویس ویدیو',url('media-library',['new'=>1,'kind'=>'video']),'i-project'];
    }
    echo '<div class="page-head"><div><p class="mn-eyebrow"><span></span> استودیوی محتوا</p><h1>محتوای جدید</h1><p class="muted">نوع محتوا را انتخاب کنید. پس از ذخیره، از همان ویرایشگر منتشرش کنید.</p></div></div><div class="studio-content-types">';
    foreach($choices as [$kind,$title,$desc,$href,$icon])echo '<a class="panel studio-type" href="'.e($href).'">'.mininote_icon($icon).'<h2>'.e($title).'</h2><p>'.e($desc).'</p><span>شروع →</span></a>';
    if(!$choices)echo '<p class="empty">مجوز ساخت محتوا در دسترس نیست.</p>';
    echo '</div>';
}
function studio_editor_action(string $action,int $id,string $label,string $confirm,bool $danger=false): void {
    echo '<form method="post" class="studio-editor-action" data-confirm="'.e($confirm).'">'.csrf_field().'<input type="hidden" name="action" value="'.e($action).'"><input type="hidden" name="id" value="'.$id.'"><button class="btn mini '.($danger?'danger':'ghost').'">'.e($label).'</button></form>';
}
function studio_publish_status(PDO $db,int $uid,string $kind,int $id): void {
    $p=work_publication($db,$kind,$id);$status=$p['status']??'private';$href='';
    if($p&&$status!=='private'&&work_publication_entity($db,$p))$href=work_url($p['slug']);
    if(!$p&&$kind==='note'&&module_public_enabled($db,'notes')){
        $note=public_entity_row($db,'note',$id,$uid);$legacy=public_listing_row($db,$uid,'note',$id);
        if($note&&((int)($legacy['is_public']??0)===1||(!(int)($legacy['private_override']??0)&&public_section_allows_row($db,'note',$note)))){
            $status='public';$href=public_item_url('note',$legacy['public_slug']??public_auto_slug('note',$id));
        }elseif($note&&($share=public_share_row($db,$uid,'note',$id))&&public_share_is_current($share)){
            $status=empty($share['password_hash'])?'unlisted':'password';$href=public_share_url($share['token']);
        }
    }
    $label=['private'=>'خصوصی / پیش‌نویس','public'=>'عمومی','unlisted'=>'فهرست‌نشده','password'=>'رمزدار'][$status]??'خصوصی';
    if($href===''){if($status!=='private')$label.=' · فعلاً در دسترس نیست';echo '<p class="muted">'.e($label).'</p>';return;}
    $listed=[];
    if($p&&$status==='public')foreach(work_placement_labels($kind) as $key=>$place)if(!empty($p[$key]))$listed[]=$place;
    echo '<p><span class="badge">'.e($label).'</span></p><p class="muted">'.($listed?'محل‌های انتخابی: '.e(implode('، ',$listed)):'صفحهٔ مستقل انتشار فعال است.').'</p><div class="mn-share-url"><a dir="ltr" href="'.e($href).'">'.e($href).'</a><button type="button" class="btn mini" data-work-copy="'.e($href).'">کپی آدرس</button><span data-copy-status aria-live="polite"></span></div>';
}
function studio_render_media_editor(PDO $db,int $uid,?array $m,string $kind): void {
    $id=(int)($m['id']??0);$kind=$m['kind']??$kind;
    studio_editor_header($id?'ویرایش '.($kind==='audio'?'صدا':'ویدیو'):($kind==='audio'?'صدای جدید':'ویدیوی جدید'),url('media-library'));
    $edit=module_user_can($db,$uid,'files',$id?'edit':'create');
    echo '<div class="studio-editor-grid"><section class="studio-writing">';
    if($edit){
        echo work_form_start('save','media',$id,'id="studio-media" class="panel stack studio-save" enctype="multipart/form-data" data-studio-media');
        echo '<label class="studio-title">عنوان <input name="title" maxlength="200" required value="'.e($m['title']??'').'"></label><label>نوع محتوا<select name="kind"><option value="audio"'.($kind==='audio'?' selected':'').'>صدا</option><option value="video"'.($kind==='video'?' selected':'').'>ویدیو</option></select></label><label>منبع<select name="source">'.($m?'<option value="keep">منبع فعلی</option>':'').'<option value="upload">آپلود فایل</option><option value="existing">فایل موجود</option><option value="auto">تشخیص از روی لینک</option><option value="direct">لینک مستقیم</option><option value="provider">YouTube، آپارات یا Vimeo</option><option value="link">کارت پیوند</option></select></label><label data-media-for="upload">فایل جدید<input type="file" name="media_file" accept="audio/*,video/*"></label>';
        $q=$db->prepare("SELECT id,original_name FROM user_files WHERE user_id=? AND (mime_type LIKE 'video/%' OR mime_type LIKE 'audio/%') ORDER BY id DESC LIMIT 250");$q->execute([$uid]);
        echo '<label data-media-for="existing">فایل موجود<select name="file_id"><option value="">انتخاب کنید</option>';
        foreach($q as $file)echo '<option value="'.(int)$file['id'].'">'.e($file['original_name']).'</option>';
        echo '</select></label><label data-media-for="auto direct provider link">آدرس HTTPS<input type="url" name="locator"></label><label>توضیحات<textarea name="description" rows="5">'.e($m['description']??'').'</textarea></label><label>متن پیاده‌شده<textarea name="transcript" rows="4">'.e($m['transcript']??'').'</textarea></label><details><summary>زیرنویس اختیاری (WebVTT)</summary><label>متن فایل VTT<textarea name="captions_vtt" rows="6" dir="ltr" placeholder="WEBVTT">'.e($m['captions_vtt']??'').'</textarea></label></details></form>';
    }
    if($m)echo work_render_player($m);
    echo '</section><aside class="studio-inspector"><section class="panel studio-save"><h2>ذخیره و انتشار</h2>';
    if($m)studio_publish_status($db,$uid,'media',$id);
    else echo '<p class="muted">خصوصی · فقط برای شما</p>';
    if($edit)echo '<button type="submit" form="studio-media" class="btn primary">ذخیرهٔ رسانه</button>';
    echo '</section>';
    if($edit){
        work_editor_placement($db,$uid,'media',$id,'studio-media');
        if(module_user_can($db,$uid,'notes','edit')&&module_user_can($db,$uid,'files','view')){
            $q=$db->prepare('SELECT n.id,n.title FROM notes n WHERE n.user_id=? AND n.is_archived=0 AND NOT EXISTS(SELECT 1 FROM work_notes w WHERE w.note_id=n.id AND w.media_id=?) ORDER BY n.updated_at DESC LIMIT 250');$q->execute([$uid,$id]);
            if($notes=$q->fetchAll()){
                echo '<details class="panel studio-save work-placement"><summary>نمایش داخل یادداشت</summary><label>افزودن به یادداشت<select form="studio-media" name="attach_note"><option value="0">انتخاب نکنید</option>';
                foreach($notes as $note)echo '<option value="'.(int)$note['id'].'">'.e($note['title']).'</option>';
                echo '</select></label><p class="muted">رسانه در صفحهٔ انتشار جدید یادداشت هم با همان سطح دسترسی نمایش داده می‌شود.</p></details>';
            }
        }
    }
    if($m){

        if(module_user_can($db,$uid,'files','delete'))echo '<details class="panel studio-save"><summary>مدیریت رسانه</summary>'.work_form_start('trash','media',$id,'data-confirm="این رسانه به سطل زباله برود؟"').'<button class="btn mini danger">انتقال به سطل زباله</button></form></details>';
    }
    echo '</aside></div>';
}
function studio_link_views(PDO $db,int $uid): void {
    $q=$db->prepare("SELECT COUNT(*) FROM trash_bin WHERE user_id=? AND entity_type='link'");$q->execute([$uid]);$n=(int)$q->fetchColumn();
    $trash=($_GET['view']??'')==='trash';
    echo '<nav class="studio-link-views" aria-label="نمای پیوندها"><a class="btn '.(!$trash?'primary':'ghost').'" href="'.e(url('links')).'">همهٔ پیوندها</a><a class="btn '.($trash?'primary':'ghost').'" href="'.e(url('links',['view'=>'trash'])).'">سطل زبالهٔ پیوندها <span class="badge">'.fa_digits($n).'</span></a></nav>';
}
function studio_link_trash(PDO $db,int $uid): void {
    $page=min(10000,max(1,request_int('p')));$offset=($page-1)*36;
    $q=$db->prepare("SELECT id,title,deleted_at FROM trash_bin WHERE user_id=? AND entity_type='link' ORDER BY id DESC LIMIT 37 OFFSET ".$offset);$q->execute([$uid]);$rows=$q->fetchAll();
    echo '<div class="page-head"><div><h1>سطل زبالهٔ پیوندها</h1><p class="muted">پیوندها را از همین‌جا بازیابی کنید.</p></div></div><section class="mn-publish-list">';
    foreach(array_slice($rows,0,36) as $row){
        echo '<article class="panel mn-publish-row"><div><h2>'.e($row['title']).'</h2><small>'.e(fa_date($row['deleted_at'])).'</small></div><div class="head-actions">';
        foreach(['restore_trash'=>['create','بازگردانی'],'purge_trash'=>['delete','حذف دائمی']] as $action=>[$ability,$label]){
            if(!module_user_can($db,$uid,'links',$ability))continue;
            echo '<form method="post"'.($ability==='delete'?' data-confirm="پیوند برای همیشه حذف شود؟"':'').'>'.csrf_field().'<input type="hidden" name="action" value="'.$action.'"><input type="hidden" name="trash_id" value="'.(int)$row['id'].'"><input type="hidden" name="return_to" value="link-trash"><button class="btn mini '.($ability==='delete'?'danger':'ghost').'">'.$label.'</button></form>';
        }
        echo '</div></article>';
    }
    if(!$rows)echo '<p class="empty">سطل زبالهٔ پیوندها خالی است.</p>';
    echo '</section>';work_pager('links',$page,count($rows)>36,['view'=>'trash']);
}

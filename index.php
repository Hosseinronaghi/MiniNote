<?php
require __DIR__ . '/app/bootstrap.php';

$page = $_GET['page'] ?? 'home';
$action = $_POST['action'] ?? '';

if (user_count($db) === 0 && $page !== 'setup') {
    redirect('index.php?page=setup');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // When Content-Length exceeds post_max_size PHP empties both $_POST and $_FILES.
    // Detect it before CSRF validation so uploads do not fail silently.
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postLimit = ini_size_to_bytes(ini_get('post_max_size'));
    if ($contentLength > 0 && $postLimit > 0 && $postLimit !== PHP_INT_MAX && $contentLength > $postLimit && empty($_POST) && empty($_FILES)) {
        flash('آپلود انجام نشد: حجم درخواست از محدودیت post_max_size هاست ('.e((string)(ini_get('post_max_size') ?: 'نامشخص')).') بیشتر است. فایل کوچک‌تر انتخاب کن یا محدودیت PHP هاست را افزایش بده.', 'error');
        $backId = (int)($_GET['id'] ?? 0);
        redirect($backId ? url('project', ['id'=>$backId]) : url('projects'));
    }
    verify_csrf();

    if ($action === 'setup' && user_count($db) === 0) {
        $displayName = trim($_POST['display_name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        if ($displayName === '' || text_len($username) < 3 || text_len($password) < 8) {
            flash('نام، نام کاربری حداقل ۳ حرف و رمز حداقل ۸ کاراکتر لازم است.', 'error');
            redirect('index.php?page=setup');
        }
        try {
            $stmt = $db->prepare('INSERT INTO users(username,password_hash,display_name,created_at) VALUES(?,?,?,?)');
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $displayName, now()]);
            login_user($db, $username, $password);
            flash('دفتر شخصی شما ساخته شد.');
            redirect(url('dashboard'));
        } catch (Throwable $e) {
            flash('این نام کاربری قابل استفاده نیست.', 'error');
            redirect('index.php?page=setup');
        }
    }


    if ($action === 'submit_stage_comment') {
        if(trim((string)($_POST['website']??''))!=='') redirect('index.php');
        $stageId=(int)($_POST['stage_id']??0);$message=trim((string)($_POST['message']??''));
        $q=$db->prepare('SELECT ps.*,p.user_id,p.allow_stage_comments FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$st=$q->fetch();
        $return='index.php';$allowed=false;
        $shareToken=trim((string)($_POST['share_token']??''));$slug=trim((string)($_POST['public_slug']??''));
        if($st){$allowed=$st['allow_comments']===null?(int)$st['allow_stage_comments']===1:(int)$st['allow_comments']===1;}
        if($shareToken!==''){$sq=$db->prepare("SELECT * FROM public_shares WHERE token=? AND entity_type='project' AND entity_id=? AND is_active=1 LIMIT 1");$sq->execute([$shareToken,(int)($st['project_id']??0)]);$shr=$sq->fetch();if(!$shr)$allowed=false;$return=public_share_url($shareToken);}
        elseif($slug!==''){$lq=$db->prepare("SELECT * FROM public_listings WHERE entity_type='project' AND entity_id=? AND public_slug=? LIMIT 1");$lq->execute([(int)($st['project_id']??0),$slug]);$listing=$lq->fetch();if(!$listing)$allowed=false;$return=public_item_url('project',$slug);}
        else $allowed=false;
        if(!$allowed||!$st||text_len($message)<2){flash('ارسال نظر برای این مرحله فعال نیست یا متن معتبر نیست.','error');redirect($return);}
        $ipHash=public_feedback_hash($config);$cut=date('Y-m-d H:i:s',time()-600);$rate=$db->prepare('SELECT COUNT(*) FROM project_stage_comments WHERE ip_hash=? AND created_at>=?');$rate->execute([$ipHash,$cut]);if((int)$rate->fetchColumn()>=5){flash('تعداد نظرها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.','error');redirect($return);}
        $db->prepare("INSERT INTO project_stage_comments(project_id,stage_id,user_id,sender_name,contact,message,status,ip_hash,created_at,updated_at) VALUES(?,?,?,?,?,?,'pending',?,?,?)")->execute([(int)$st['project_id'],$stageId,(int)$st['user_id'],text_substr(trim((string)($_POST['sender_name']??'')),0,80),text_substr(trim((string)($_POST['contact']??'')),0,160),text_substr($message,0,2500),$ipHash,now(),now()]);
        flash('نظر برای بررسی ارسال شد.');redirect($return);
    }

    if ($action === 'login') {
        if (login_user($db, trim($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''))) {
            redirect(url('dashboard'));
        }
        usleep(350000);
        flash('نام کاربری یا رمز عبور درست نیست.', 'error');
        redirect('login.php');
    }

    if ($action === 'logout') {
        logout_user();
        redirect('index.php');
    }


    if ($action === 'submit_public_link_suggestion') {
        $owner=(int)($_POST['owner_user_id']??0);
        if(trim((string)($_POST['website']??''))!=='') redirect(public_collection_url('link'));
        $url=normalize_http_url($_POST['url']??'');$title=trim((string)($_POST['title']??''));
        if($owner<1||$url===''||$title===''){flash('عنوان و آدرس معتبر لازم است.','error');redirect(public_collection_url('link'));}
        $norm=normalized_link_url($url);$ipHash=public_feedback_hash($config);$cutoff=date('Y-m-d H:i:s',time()-600);
        $rate=$db->prepare('SELECT COUNT(*) FROM public_link_suggestions WHERE ip_hash=? AND created_at>=?');$rate->execute([$ipHash,$cutoff]);
        if((int)$rate->fetchColumn()>=3){flash('تعداد پیشنهادها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.','error');redirect(public_collection_url('link'));}
        $db->prepare('INSERT INTO public_link_suggestions(user_id,url,normalized_url,title,description,link_type,folder,tags,favicon_url,sender_name,contact,status,ip_hash,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,"new",?,?,?)')->execute([$owner,$url,$norm,text_substr($title,0,300),text_substr(trim((string)($_POST['description']??'')),0,2000),text_substr(trim((string)($_POST['link_type']??'website')),0,60),text_substr(trim((string)($_POST['folder']??'')),0,240),text_substr(trim((string)($_POST['tags']??'')),0,500),normalize_http_url($_POST['favicon_url']??''),text_substr(trim((string)($_POST['sender_name']??'')),0,80),text_substr(trim((string)($_POST['contact']??'')),0,160),$ipHash,now(),now()]);
        flash('پیوند برای بررسی ارسال شد.');redirect(public_collection_url('link'));
    }

    if ($action === 'submit_public_feedback') {
        $ctx=public_feedback_context_from_post($db);
        if(!$ctx){ flash('این صفحه امکان دریافت پیشنهاد ندارد یا دیگر در دسترس نیست.', 'error'); redirect('index.php'); }
        if(trim((string)($_POST['website']??''))!==''){ redirect((string)$ctx['redirect']); }
        $message=trim((string)($_POST['message']??''));
        $name=trim((string)($_POST['sender_name']??''));
        $contact=trim((string)($_POST['contact']??''));
        $related=normalize_http_url($_POST['related_url']??'');
        if(text_len($message)<3){ flash('متن پیشنهاد خیلی کوتاه است.', 'error'); redirect((string)$ctx['redirect']); }
        $ipHash=public_feedback_hash($config); $cutoff=date('Y-m-d H:i:s',time()-600);
        $rate=$db->prepare('SELECT COUNT(*) FROM public_feedback WHERE ip_hash=? AND created_at>=?');$rate->execute([$ipHash,$cutoff]);
        if((int)$rate->fetchColumn()>=3){ flash('تعداد ارسال‌ها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.', 'error'); redirect((string)$ctx['redirect']); }
        $db->prepare('INSERT INTO public_feedback(user_id,entity_type,entity_id,source,source_ref,sender_name,contact,message,related_url,status,ip_hash,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,"new",?,?,?)')->execute([(int)$ctx['user_id'],(string)$ctx['entity_type'],(int)$ctx['entity_id'],(string)$ctx['source'],(string)$ctx['source_ref'],text_substr($name,0,80),text_substr($contact,0,160),text_substr($message,0,4000),$related,$ipHash,now(),now()]);
        flash('پیشنهاد با موفقیت ارسال شد.'); redirect((string)$ctx['redirect']);
    }

    $user = require_auth();
    $uid = (int)$user['id'];

    switch ($action) {
        case 'attach_entity_media':
            $type=trim((string)($_POST['entity_type']??''));$eid=(int)($_POST['entity_id']??0);$fid=(int)($_POST['file_id']??0);$mode=(string)($_POST['display_mode']??'auto');$caption=text_substr(trim((string)($_POST['caption']??'')),0,500);if(!in_array($mode,['auto','inline','attachment'],true))$mode='auto';$scope=(string)($_POST['access_scope']??'inherit');if(!in_array($scope,['inherit','private','share','public'],true))$scope='inherit';
            if(media_entity_owner($db,$type,$eid,$uid)){$q=$db->prepare('SELECT id FROM user_files WHERE id=? AND user_id=?');$q->execute([$fid,$uid]);if($q->fetchColumn()){$pq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM entity_media_links WHERE entity_type=? AND entity_id=?');$pq->execute([$type,$eid]);$db->prepare('INSERT OR REPLACE INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$type,$eid,$fid,$mode,$caption,(int)$pq->fetchColumn(),now(),now(),$scope,bin2hex(random_bytes(24))]);flash('فایل متصل شد.');}}redirect(media_entity_return($db,$type,$eid));
        case 'upload_entity_media':
            $type=trim((string)($_POST['entity_type']??''));$eid=(int)($_POST['entity_id']??0);$mode=(string)($_POST['display_mode']??'auto');$caption=text_substr(trim((string)($_POST['caption']??'')),0,500);if(!in_array($mode,['auto','inline','attachment'],true))$mode='auto';$scope=(string)($_POST['access_scope']??'inherit');if(!in_array($scope,['inherit','private','share','public'],true))$scope='inherit';if(!media_entity_owner($db,$type,$eid,$uid)){flash('مقصد نامعتبر است.','error');redirect(url('dashboard'));}$f=$_FILES['media_file']??null;if(!$f||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('آپلود انجام نشد.','error');redirect(media_entity_return($db,$type,$eid));}
            try{$name=safe_filename((string)$f['name']);$info=validate_managed_upload((string)$f['tmp_name'],$name);$name=(string)$info['name'];$dir=ensure_upload_dir($config);$stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;if(!@move_uploaded_file((string)$f['tmp_name'],$dest)&&!@copy((string)$f['tmp_name'],$dest))throw new RuntimeException('انتقال فایل ناموفق بود.');@chmod($dest,0600);$db->beginTransaction();$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$name,$stored,(int)filesize($dest),$info['ext'],$info['mime'],$caption,now(),now()]);$fid=(int)$db->lastInsertId();$pq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM entity_media_links WHERE entity_type=? AND entity_id=?');$pq->execute([$type,$eid]);$db->prepare('INSERT INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$type,$eid,$fid,$mode,$caption,(int)$pq->fetchColumn(),now(),now(),$scope,bin2hex(random_bytes(24))]);$db->commit();flash('فایل آپلود و متصل شد.');}catch(Throwable $e){if($db->inTransaction())$db->rollBack();if(isset($dest)&&is_file($dest))@unlink($dest);flash('آپلود ناموفق بود: '.$e->getMessage(),'error');}redirect(media_entity_return($db,$type,$eid));
        case 'detach_entity_media':
            $mid=(int)($_POST['media_id']??0);$q=$db->prepare('SELECT * FROM entity_media_links WHERE id=?');$q->execute([$mid]);$m=$q->fetch();if($m&&media_entity_owner($db,(string)$m['entity_type'],(int)$m['entity_id'],$uid)){$db->prepare('DELETE FROM entity_media_links WHERE id=?')->execute([$mid]);flash('پیوست جدا شد؛ فایل اصلی در فایل‌های من باقی ماند.');redirect(media_entity_return($db,(string)$m['entity_type'],(int)$m['entity_id']));}redirect(url('dashboard'));
        case 'save_note_category':
            $cid=(int)($_POST['category_id']??0);$name=normalize_content_category((string)($_POST['name']??''));
            if($name===''){flash('نام دسته‌بندی را وارد کن.','error');redirect(url('notes'));}
            try{if($cid){$q=$db->prepare('SELECT * FROM note_categories WHERE id=? AND user_id=?');$q->execute([$cid,$uid]);$old=$q->fetch();if($old){$db->prepare('UPDATE note_categories SET name=?,updated_at=? WHERE id=? AND user_id=?')->execute([$name,now(),$cid,$uid]);$db->prepare('UPDATE notes SET category=? WHERE user_id=? AND category=?')->execute([$name,$uid,$old['name']]);}}else{$pos=(int)$db->query('SELECT COALESCE(MAX(position),-1)+1 FROM note_categories WHERE user_id='.(int)$uid)->fetchColumn();$db->prepare('INSERT INTO note_categories(user_id,name,position,is_archived,created_at,updated_at) VALUES(?,?,?,0,?,?)')->execute([$uid,$name,$pos,now(),now()]);}flash('دسته‌بندی ذخیره شد.');}catch(Throwable $e){flash('این نام دسته‌بندی قبلاً وجود دارد.','error');}
            redirect(url('notes'));

        case 'archive_note_category':
            $cid=(int)($_POST['category_id']??0);$db->prepare('UPDATE note_categories SET is_archived=1,updated_at=? WHERE id=? AND user_id=?')->execute([now(),$cid,$uid]);flash('دسته‌بندی آرشیو شد.');redirect(url('notes'));

        case 'attach_note_media':
            $noteId=(int)($_POST['note_id']??0);if(!owned_row($db,'notes',$noteId,$uid))redirect(url('notes'));
            $fileId=(int)($_POST['user_file_id']??0);$manual=trim((string)($_POST['public_filename']??''));$caption=trim((string)($_POST['caption']??''));$media='file';
            if($fileId){$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$fileId,$uid]);$f=$q->fetch();if(!$f){flash('فایل پیدا نشد.','error');redirect(url('note',['id'=>$noteId]));}$ext=strtolower((string)$f['file_ext']);}
            else{$all=public_manual_files($config);$match=null;foreach($all as $mf)if(($mf['relative']??'')===$manual){$match=$mf;break;}if(!$match){flash('فایل عمومی پیدا نشد.','error');redirect(url('note',['id'=>$noteId]));}$ext=(string)$match['ext'];}
            if(in_array($ext,['jpg','jpeg','png','webp','gif','svg'],true))$media='image';elseif(in_array($ext,['mp3','wav','m4a','ogg','aac','flac'],true))$media='audio';elseif(in_array($ext,['mp4','webm','mov','m4v'],true))$media='video';
            $posq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM note_media WHERE note_id=?');$posq->execute([$noteId]);$db->prepare('INSERT INTO note_media(note_id,user_file_id,public_filename,media_type,caption,position,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$noteId,$fileId?:null,$fileId?'':$manual,$media,$caption,(int)$posq->fetchColumn(),now()]);flash('رسانه به یادداشت اضافه شد.');redirect(url('note',['id'=>$noteId]));

        case 'detach_note_media':
            $mid=(int)($_POST['media_id']??0);$q=$db->prepare('SELECT nm.note_id,n.user_id FROM note_media nm JOIN notes n ON n.id=nm.note_id WHERE nm.id=?');$q->execute([$mid]);$m=$q->fetch();if($m&&(int)$m['user_id']===$uid)$db->prepare('DELETE FROM note_media WHERE id=?')->execute([$mid]);redirect(url('note',['id'=>$m['note_id']??0]));

        case 'save_note':
            $id = (int)($_POST['id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $body = sanitize_note_html((string)($_POST['body'] ?? ''));
            $category = normalize_content_category($_POST['category'] ?? 'عمومی');
            if ($title === '') $title = 'یادداشت بدون عنوان';
            if ($id && owned_row($db, 'notes', $id, $uid)) {
                professional_snapshot_entity($db,$uid,'note',$id);
                $db->prepare('UPDATE notes SET title=?,body=?,category=?,updated_at=? WHERE id=? AND user_id=?')->execute([$title,$body,$category,now(),$id,$uid]);
                flash('یادداشت ذخیره شد.');
            } else {
                $db->prepare('INSERT INTO notes(user_id,title,body,category,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$title,$body,$category,now(),now()]);
                $id = (int)$db->lastInsertId();
                flash('یادداشت ساخته شد.');
            }
            redirect(url('note', ['id'=>$id]));

        case 'toggle_note_pin':
            $id = (int)$_POST['id'];
            if ($row = owned_row($db,'notes',$id,$uid)) {
                $db->prepare('UPDATE notes SET is_pinned=?,updated_at=? WHERE id=?')->execute([$row['is_pinned']?0:1,now(),$id]);
            }
            redirect(url('notes'));

        case 'archive_note':
            $id = (int)$_POST['id'];
            if ($row = owned_row($db,'notes',$id,$uid)) {
                $db->prepare('UPDATE notes SET is_archived=?,updated_at=? WHERE id=?')->execute([$row['is_archived']?0:1,now(),$id]);
            }
            redirect(url('notes'));

        case 'delete_note':
            $id=(int)$_POST['id'];if(professional_trash_entity($db,$uid,'note',$id)){$db->prepare('DELETE FROM notes WHERE id=?')->execute([$id]);flash('یادداشت به سطل زباله منتقل شد.');}redirect(url('notes'));

        case 'save_checklist':
            $id = (int)($_POST['id'] ?? 0);
            $title = trim($_POST['title'] ?? '') ?: 'چک‌لیست بدون عنوان';
            $description = trim($_POST['description'] ?? '');
            $projectId=(int)($_POST['project_id']??0); if($projectId && !owned_row($db,'projects',$projectId,$uid))$projectId=0;
            $subject=trim((string)($_POST['subject']??''));
            $reminderAt=normalize_reminder_at((string)($_POST['reminder_date']??''),(string)($_POST['reminder_time']??''));
            if ($id && owned_row($db,'checklists',$id,$uid)) {
                professional_snapshot_entity($db,$uid,'checklist',$id);
                $db->prepare('UPDATE checklists SET title=?,description=?,project_id=?,subject=?,reminder_at=?,updated_at=? WHERE id=? AND user_id=?')->execute([$title,$description,$projectId?:null,$subject,$reminderAt,now(),$id,$uid]);
            } else {
                $db->prepare('INSERT INTO checklists(user_id,title,description,project_id,subject,reminder_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$uid,$title,$description,$projectId?:null,$subject,$reminderAt,now(),now()]);
                $id = (int)$db->lastInsertId();
            }
            flash('چک‌لیست ذخیره شد.');
            redirect(url('checklist',['id'=>$id]));

        case 'add_checklist_item':
            $listId = (int)$_POST['checklist_id'];
            $parentItemId=max(0,(int)($_POST['parent_item_id']??0));
            $content = trim($_POST['content'] ?? '');
            $linkUrl = normalize_http_url($_POST['link_url'] ?? '');
            if ($content !== '' && owned_row($db,'checklists',$listId,$uid)) {
                $posStmt = $db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM checklist_items WHERE checklist_id=? AND COALESCE(parent_item_id,0)=?');
                if($parentItemId){$pq=$db->prepare('SELECT id FROM checklist_items WHERE id=? AND checklist_id=?');$pq->execute([$parentItemId,$listId]);if(!$pq->fetchColumn())$parentItemId=0;}
                $posStmt->execute([$listId,$parentItemId]);
                $pos = (int)$posStmt->fetchColumn();
                $description=trim((string)($_POST['description']??''));$db->prepare('INSERT INTO checklist_items(checklist_id,parent_item_id,content,description,link_url,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$listId,$parentItemId?:null,$content,$description,$linkUrl,$pos,now(),now()]);
                if($parentItemId)recalc_checklist_item_completion($db,$parentItemId);
                sync_checklist_completion($db,$listId); sync_checklist_applications($db,$listId);
            }
            redirect(url('checklist',['id'=>$listId]));

        case 'toggle_checklist_item':
            $itemId = (int)$_POST['item_id'];
            $stmt = $db->prepare('SELECT ci.*,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=?');
            $stmt->execute([$itemId]); $item=$stmt->fetch();
            if ($item && (int)$item['user_id']===$uid) {
                $willDone = !$item['is_done'];
                $db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$willDone?1:0,$willDone?now():null,now(),$itemId]);
                recalc_checklist_item_completion($db,$itemId);
                sync_checklist_completion($db,(int)$item['checklist_id']); sync_checklist_applications($db,(int)$item['checklist_id']);
                redirect(url('checklist',['id'=>$item['checklist_id']]));
            }
            redirect(url('checklists'));

        case 'edit_checklist_item':
            $itemId=(int)$_POST['item_id']; $content=trim($_POST['content']??''); $linkUrl=normalize_http_url($_POST['link_url']??''); $reminderAt=normalize_reminder_at((string)($_POST['reminder_date']??''),(string)($_POST['reminder_time']??''));
            $stmt=$db->prepare('SELECT ci.checklist_id,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=?');
            $stmt->execute([$itemId]); $item=$stmt->fetch();
            if ($item && (int)$item['user_id']===$uid && $content!=='') {$description=trim((string)($_POST['description']??''));$db->prepare('UPDATE checklist_items SET content=?,description=?,link_url=?,reminder_at=?,updated_at=? WHERE id=?')->execute([$content,$description,$linkUrl,$reminderAt,now(),$itemId]);sync_checklist_applications($db,(int)$item['checklist_id']);}
            redirect(url('checklist',['id'=>$item['checklist_id'] ?? 0]));

        case 'delete_checklist_item':
            $itemId=(int)$_POST['item_id'];
            $stmt=$db->prepare('SELECT ci.checklist_id,ci.parent_item_id,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=?');
            $stmt->execute([$itemId]); $item=$stmt->fetch();
            if ($item && (int)$item['user_id']===$uid) {
                $idsQ=$db->prepare('WITH RECURSIVE kids(id) AS (SELECT ? UNION ALL SELECT ci.id FROM checklist_items ci JOIN kids k ON ci.parent_item_id=k.id) SELECT id FROM kids');
                $idsQ->execute([$itemId]); $ids=array_map('intval',$idsQ->fetchAll(PDO::FETCH_COLUMN));
                if($ids){$ph=implode(',',array_fill(0,count($ids),'?'));$db->prepare("DELETE FROM entity_media_links WHERE entity_type='checklist_item' AND entity_id IN ($ph)")->execute($ids);$db->prepare("DELETE FROM checklist_items WHERE id IN ($ph)")->execute($ids);}
                $parent=(int)($item['parent_item_id']??0); if($parent) recalc_checklist_item_completion($db,$parent);
                sync_checklist_completion($db,(int)$item['checklist_id']); sync_checklist_applications($db,(int)$item['checklist_id']);
            }
            redirect(url('checklist',['id'=>$item['checklist_id'] ?? 0]));

        case 'archive_checklist':
            $id=(int)$_POST['id']; if($r=owned_row($db,'checklists',$id,$uid)) $db->prepare('UPDATE checklists SET is_archived=?,updated_at=? WHERE id=?')->execute([$r['is_archived']?0:1,now(),$id]);
            redirect(url('checklists'));

        case 'delete_checklist':
            $id=(int)$_POST['id'];if(professional_trash_entity($db,$uid,'checklist',$id)){$db->prepare('DELETE FROM checklists WHERE id=?')->execute([$id]);flash('چک‌لیست به سطل زباله منتقل شد.');}redirect(url('checklists'));

        case 'save_project':
            $id=(int)($_POST['id']??0);
            $title=trim($_POST['title']??'') ?: 'پروژه بدون عنوان';
            $desc=trim($_POST['description']??'');
            $category=normalize_content_category($_POST['category']??'عمومی');
            $status=$_POST['status']??'active';
            $priority=$_POST['priority']??'normal';
            $projectType=$_POST['project_type']??'other';
            $projectUrl=normalize_http_url($_POST['project_url']??'');
            $adminUrl=normalize_http_url($_POST['admin_url']??'');
            $repoUrl=normalize_http_url($_POST['repository_url']??'');
            $currentVersion=trim($_POST['current_version']??'');
            $techStack=trim($_POST['tech_stack']??'');
            $clientName=trim($_POST['client_name']??'');
            $tags=trim($_POST['tags']??'');
            $startDate=normalize_project_date($_POST['start_date']??'');
            $dueDate=normalize_project_date($_POST['due_date']??'');
            $reminderAt=normalize_reminder_at((string)($_POST['reminder_date']??''),(string)($_POST['reminder_time']??''));
            if(!in_array($status,['planning','active','paused','maintenance','done'],true)) $status='active';
            if(!in_array($priority,['low','normal','high','urgent'],true)) $priority='normal';
            if(!array_key_exists($projectType,project_types())) $projectType='other';
            if($id && owned_row($db,'projects',$id,$uid)) {
                professional_snapshot_entity($db,$uid,'project',$id);
                $db->prepare('UPDATE projects SET title=?,description=?,category=?,project_type=?,project_url=?,admin_url=?,repository_url=?,current_version=?,tech_stack=?,client_name=?,tags=?,start_date=?,due_date=?,priority=?,status=?,reminder_at=?,updated_at=? WHERE id=? AND user_id=?')
                   ->execute([$title,$desc,$category,$projectType,$projectUrl,$adminUrl,$repoUrl,$currentVersion,$techStack,$clientName,$tags,$startDate,$dueDate,$priority,$status,$reminderAt,now(),$id,$uid]);
            } else {
                $db->prepare('INSERT INTO projects(user_id,title,description,category,project_type,project_url,admin_url,repository_url,current_version,tech_stack,client_name,tags,start_date,due_date,priority,status,reminder_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                   ->execute([$uid,$title,$desc,$category,$projectType,$projectUrl,$adminUrl,$repoUrl,$currentVersion,$techStack,$clientName,$tags,$startDate,$dueDate,$priority,$status,$reminderAt,now(),now()]);
                $id=(int)$db->lastInsertId();
            }
            $desiredPublicSlug=trim((string)($_POST['public_slug']??''));
            if($desiredPublicSlug!==''){
                $listing=public_listing_row($db,$uid,'project',$id);
                $slug=public_unique_slug($db,'project',$desiredPublicSlug,$title,$id,(int)($listing['id']??0));
                if($listing){$db->prepare('UPDATE public_listings SET public_slug=?,updated_at=? WHERE id=?')->execute([$slug,now(),$listing['id']]);}
                else{$db->prepare('INSERT INTO public_listings(user_id,entity_type,entity_id,public_slug,is_public,show_on_home,allow_feedback,created_at,updated_at) VALUES(?,?,?,?,0,0,0,?,?)')->execute([$uid,'project',$id,$slug,now(),now()]);}
            }
            flash('مشخصات پروژه ذخیره شد.'); redirect(url('project',['id'=>$id]));

        case 'add_project_stage':
            $projectId=(int)($_POST['project_id']??0);$parentStageId=(int)($_POST['parent_stage_id']??0);$sourceType=(string)($_POST['stage_source']??'manual');$sourceId=(int)($_POST['source_id']??0);
            $title=trim((string)($_POST['title']??''));$desc=trim((string)($_POST['description']??''));$linkUrl=normalize_http_url($_POST['link_url']??'');$weight=max(0.1,min(100,(float)($_POST['weight']??1)));
            if(!owned_row($db,'projects',$projectId,$uid))redirect(url('projects'));if($parentStageId){$pq=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$pq->execute([$parentStageId,$projectId]);if(!$pq->fetchColumn())$parentStageId=0;}
            $sourceRow=null;
            if($sourceType==='template' && $sourceId){$sourceRow=owned_row($db,'workflow_templates',$sourceId,$uid);if($sourceRow){if($title==='')$title=(string)$sourceRow['title'];if($desc==='')$desc=(string)($sourceRow['description']??'');}else $sourceType='manual';}
            elseif($sourceType==='checklist' && $sourceId){$sourceRow=owned_row($db,'checklists',$sourceId,$uid);if($sourceRow){if($title==='')$title=(string)$sourceRow['title'];if($desc==='')$desc=(string)($sourceRow['description']??'');}else $sourceType='manual';}
            else $sourceType='manual';
            if($title===''){flash('برای مرحله یک عنوان وارد کن یا قالب/چک‌لیست انتخاب کن.','error');redirect(url('project',['id'=>$projectId]));}
            $s=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stages WHERE project_id=? AND COALESCE(parent_stage_id,0)=?');$s->execute([$projectId,$parentStageId]);$pos=(int)$s->fetchColumn();
            $db->prepare('INSERT INTO project_stages(project_id,parent_stage_id,title,description,link_url,weight,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$projectId,$parentStageId?:null,$title,$desc,$linkUrl,$weight,$pos,now(),now()]);
            $stageId=(int)$db->lastInsertId();
            if($sourceType==='template' && $sourceRow){$db->prepare('INSERT OR REPLACE INTO project_stage_template_links(project_id,stage_id,template_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$projectId,$stageId,$sourceId,now(),now()]);$q=$db->prepare('SELECT * FROM workflow_template_stages WHERE template_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$q->execute([$sourceId]);$ins=$db->prepare('INSERT INTO project_stage_template_items(project_id,stage_id,template_id,template_stage_id,parent_template_stage_id,title,description,link_url,position,is_done,completed_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');foreach($q as$it){$done=!empty($it['is_done'])?1:0;$ins->execute([$projectId,$stageId,$sourceId,(int)$it['id'],(int)($it['parent_stage_id']??0)?:null,$it['title'],$it['description']??'',$it['link_url']??'',(int)$it['position'],$done,$done?($it['completed_at']??now()):null,now(),now()]);}}
            if($sourceType==='checklist' && $sourceRow){$db->prepare('INSERT OR REPLACE INTO project_stage_checklist_links(project_id,stage_id,checklist_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$projectId,$stageId,$sourceId,now(),now()]);ensure_project_stage_checklist_sync($db,$stageId);}
            $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]);
            recalc_project_stage_completion($db,$stageId);if($parentStageId)recalc_project_stage_completion($db,$parentStageId);
            flash($sourceType==='manual'?'مرحله اضافه شد.':($sourceType==='template'?'مرحله همراه زیرمرحله‌های قالب اضافه شد.':'مرحله همراه موارد چک‌لیست اضافه شد.'));
            redirect(url('project',['id'=>$projectId]));

        case 'toggle_project_stage':
            $depStageId=(int)($_POST['stage_id']??0);if($depStageId&&professional_stage_blocked($db,$depStageId)){flash('این مرحله به مرحله تکمیل‌نشده دیگری وابسته است.','error');$qq=$db->prepare('SELECT project_id FROM project_stages WHERE id=?');$qq->execute([$depStageId]);redirect(url('project',['id'=>(int)$qq->fetchColumn()]));}
            $stageId=(int)$_POST['stage_id'];
            $s=$db->prepare('SELECT ps.*,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid) {
                $willDone=empty($stage['is_done']);
                $db->prepare('UPDATE project_stages SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$willDone?1:0,$willDone?now():null,now(),$stageId]);
                $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$stage['project_id']]);
                if(!empty($stage['parent_stage_id']))recalc_project_stage_completion($db,(int)$stage['parent_stage_id']);
                redirect(url('project',['id'=>$stage['project_id']]));
            }
            redirect(url('projects'));

        case 'edit_project_stage':
            $stageId=(int)$_POST['stage_id']; $title=trim($_POST['title']??''); $desc=trim($_POST['description']??''); $linkUrl=normalize_http_url($_POST['link_url']??''); $weight=max(0.1,min(100,(float)($_POST['weight']??1))); $reminderAt=normalize_reminder_at((string)($_POST['reminder_date']??''),(string)($_POST['reminder_time']??''));
            $s=$db->prepare('SELECT ps.project_id,ps.parent_stage_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid && $title!=='') $db->prepare('UPDATE project_stages SET title=?,description=?,link_url=?,weight=?,reminder_at=?,updated_at=? WHERE id=?')->execute([$title,$desc,$linkUrl,$weight,$reminderAt,now(),$stageId]);
            redirect(url('project',['id'=>$stage['project_id'] ?? 0]));

        case 'delete_project_stage':
            $stageId=(int)$_POST['stage_id'];
            $s=$db->prepare('SELECT ps.project_id,ps.parent_stage_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid){$parent=(int)($stage['parent_stage_id']??0);$ids=array_reverse(project_stage_descendant_ids($db,$stageId));$del=$db->prepare('DELETE FROM project_stages WHERE id=?');foreach($ids as$cid)$del->execute([$cid]);$del->execute([$stageId]);if($parent)recalc_project_stage_completion($db,$parent);}
            redirect(url('project',['id'=>$stage['project_id'] ?? 0]));

        case 'link_note_to_project_stage':
            $projectId=(int)($_POST['project_id']??0);$stageId=(int)($_POST['stage_id']??0);$noteId=(int)($_POST['note_id']??0);$showPublic=!empty($_POST['show_public'])?1:0;
            if(owned_row($db,'projects',$projectId,$uid) && owned_row($db,'notes',$noteId,$uid)){$q=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$q->execute([$stageId,$projectId]);if($q->fetchColumn()){$posQ=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stage_note_links WHERE stage_id=?');$posQ->execute([$stageId]);$db->prepare('INSERT OR REPLACE INTO project_stage_note_links(project_id,stage_id,note_id,show_public,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$projectId,$stageId,$noteId,$showPublic,(int)$posQ->fetchColumn(),now(),now()]);}}
            redirect(url('project',['id'=>$projectId]));

        case 'create_note_for_project_stage':
            $projectId=(int)($_POST['project_id']??0);$stageId=(int)($_POST['stage_id']??0);$title=trim((string)($_POST['title']??''));$body=(string)($_POST['body']??'');$showPublic=!empty($_POST['show_public'])?1:0;
            if($title!=='' && owned_row($db,'projects',$projectId,$uid)){$q=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$q->execute([$stageId,$projectId]);if($q->fetchColumn()){$db->prepare('INSERT INTO notes(user_id,title,body,category,is_pinned,is_archived,created_at,updated_at) VALUES(?,?,?,?,0,0,?,?)')->execute([$uid,$title,$body,'عمومی',now(),now()]);$noteId=(int)$db->lastInsertId();$posQ=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stage_note_links WHERE stage_id=?');$posQ->execute([$stageId]);$db->prepare('INSERT INTO project_stage_note_links(project_id,stage_id,note_id,show_public,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$projectId,$stageId,$noteId,$showPublic,(int)$posQ->fetchColumn(),now(),now()]);}}
            redirect(url('project',['id'=>$projectId]));

        case 'unlink_note_from_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$noteId=(int)($_POST['note_id']??0);$q=$db->prepare('SELECT ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$sr=$q->fetch();if($sr&&(int)$sr['user_id']===$uid)$db->prepare('DELETE FROM project_stage_note_links WHERE stage_id=? AND note_id=?')->execute([$stageId,$noteId]);redirect(url('project',['id'=>(int)($sr['project_id']??0)]));

        case 'toggle_project_stage_note_public':
            $stageId=(int)($_POST['stage_id']??0);$noteId=(int)($_POST['note_id']??0);$q=$db->prepare('SELECT ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$sr=$q->fetch();if($sr&&(int)$sr['user_id']===$uid)$db->prepare('UPDATE project_stage_note_links SET show_public=CASE WHEN show_public=1 THEN 0 ELSE 1 END,updated_at=? WHERE stage_id=? AND note_id=?')->execute([now(),$stageId,$noteId]);redirect(url('project',['id'=>(int)($sr['project_id']??0)]));

        case 'add_project_supplement':
            $projectId=(int)($_POST['project_id']??0); if(!owned_row($db,'projects',$projectId,$uid)) redirect(url('projects'));
            $title=trim((string)($_POST['title']??''))?:'توضیح تکمیلی'; $body=trim((string)($_POST['body']??'')); $linkUrl=normalize_http_url($_POST['link_url']??''); $stageId=(int)($_POST['stage_id']??0);
            if($stageId){$q=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$q->execute([$stageId,$projectId]);if(!$q->fetchColumn())$stageId=0;}
            $showPublic=!empty($_POST['show_public'])?1:0; $q=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_supplemental_notes WHERE project_id=?');$q->execute([$projectId]);$pos=(int)$q->fetchColumn();
            $db->prepare('INSERT INTO project_supplemental_notes(project_id,stage_id,title,body,link_url,show_public,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$projectId,$stageId?:null,$title,$body,$linkUrl,$showPublic,$pos,now(),now()]);
            $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]); flash('توضیح تکمیلی اضافه شد.'); redirect(url('project',['id'=>$projectId]));

        case 'edit_project_supplement':
            $sid=(int)($_POST['supplement_id']??0); $q=$db->prepare('SELECT sn.project_id,p.user_id FROM project_supplemental_notes sn JOIN projects p ON p.id=sn.project_id WHERE sn.id=?');$q->execute([$sid]);$sn=$q->fetch(); if(!$sn||(int)$sn['user_id']!==$uid)redirect(url('projects'));
            $projectId=(int)$sn['project_id'];$stageId=(int)($_POST['stage_id']??0); if($stageId){$q=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$q->execute([$stageId,$projectId]);if(!$q->fetchColumn())$stageId=0;}
            $title=trim((string)($_POST['title']??''))?:'توضیح تکمیلی';$body=trim((string)($_POST['body']??''));$linkUrl=normalize_http_url($_POST['link_url']??'');$showPublic=!empty($_POST['show_public'])?1:0;
            $db->prepare('UPDATE project_supplemental_notes SET stage_id=?,title=?,body=?,link_url=?,show_public=?,updated_at=? WHERE id=?')->execute([$stageId?:null,$title,$body,$linkUrl,$showPublic,now(),$sid]); $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]); flash('توضیح تکمیلی ویرایش شد.'); redirect(url('project',['id'=>$projectId]));

        case 'delete_project_supplement':
            $sid=(int)($_POST['supplement_id']??0);$q=$db->prepare('SELECT sn.project_id,p.user_id FROM project_supplemental_notes sn JOIN projects p ON p.id=sn.project_id WHERE sn.id=?');$q->execute([$sid]);$sn=$q->fetch();
            if($sn&&(int)$sn['user_id']===$uid){$db->prepare('DELETE FROM project_supplemental_notes WHERE id=?')->execute([$sid]);flash('توضیح تکمیلی حذف شد.');redirect(url('project',['id'=>$sn['project_id']]));} redirect(url('projects'));

        case 'archive_project':
            $id=(int)$_POST['id']; if($r=owned_row($db,'projects',$id,$uid)) $db->prepare('UPDATE projects SET is_archived=?,updated_at=? WHERE id=?')->execute([$r['is_archived']?0:1,now(),$id]);
            redirect(url('projects'));

        case 'upload_project_zip':
        case 'upload_project_file':
            $projectId=(int)($_POST['project_id']??0);
            if(!owned_row($db,'projects',$projectId,$uid)) redirect(url('projects'));
            $file=$_FILES['project_file']??($_FILES['project_zip']??null);
            $effectiveMax=effective_project_upload_limit_bytes($config);
            if(!$file) {
                flash('هیچ فایل آپلودی به PHP نرسید. محدودیت‌های upload_max_filesize و post_max_size هاست را بررسی کن.','error');
                redirect(url('project',['id'=>$projectId]));
            }
            $uploadError=(int)($file['error']??UPLOAD_ERR_NO_FILE);
            if($uploadError!==UPLOAD_ERR_OK) {
                flash('آپلود انجام نشد: '.upload_error_message($uploadError).' (upload_max_filesize='.(ini_get('upload_max_filesize')?:'نامشخص').', post_max_size='.(ini_get('post_max_size')?:'نامشخص').')','error');
                redirect(url('project',['id'=>$projectId]));
            }
            $original=safe_filename((string)$file['name']);
            $size=(int)($file['size']??0);
            if($size<=0) {
                flash('فایل خالی است یا اندازه آن توسط PHP گزارش نشده است.','error');
                redirect(url('project',['id'=>$projectId]));
            }
            if($size>$effectiveMax) {
                flash('حجم فایل '.format_bytes($size).' است، اما سقف واقعی این هاست برای آپلود پروژه حدود '.format_bytes($effectiveMax).' است.','error');
                redirect(url('project',['id'=>$projectId]));
            }
            if(!is_uploaded_file((string)$file['tmp_name'])) {
                flash('فایل موقت آپلود معتبر نیست؛ تنظیمات پوشه موقت PHP را بررسی کن.','error');
                redirect(url('project',['id'=>$projectId]));
            }
            try{$info=validate_managed_upload((string)$file['tmp_name'],$original);}catch(Throwable $e){flash($e->getMessage(),'error');redirect(url('project',['id'=>$projectId]));}
            try {
                $dir=ensure_upload_dir($config);
            } catch (Throwable $e) {
                flash('ذخیره فایل ممکن نیست: '.$e->getMessage().' مسیر: '.($config['upload_path']??'مسیر امن فایل‌های پروژه'),'error');
                redirect(url('project',['id'=>$projectId]));
            }
            $stored=bin2hex(random_bytes(18)).'.'.$info['ext'];
            $dest=$dir.DIRECTORY_SEPARATOR.$stored;
            if(!@move_uploaded_file($file['tmp_name'],$dest)) {
                $last=error_get_last();
                flash('فایل به سرور رسید ولی انتقال آن به پوشه پروژه انجام نشد.'.(!empty($last['message'])?' جزئیات: '.$last['message']:''),'error');
                redirect(url('project',['id'=>$projectId]));
            }
            @chmod($dest,0600);
            $version=trim($_POST['version_label']??'');
            $note=trim($_POST['file_note']??'');
            try {
                $db->beginTransaction();
                $db->prepare('INSERT INTO project_files(project_id,original_name,stored_name,file_size,file_ext,mime_type,version_label,note,created_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$projectId,$original,$stored,$size,$info['ext'],$info['mime'],$version,$note,now()]);
                $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                @unlink($dest);
                flash('فایل آپلود شد ولی ثبت آن در دیتابیس ناموفق بود.','error');
                redirect(url('project',['id'=>$projectId]));
            }
            flash('فایل پروژه با موفقیت ثبت شد ('.format_bytes($size).').');
            redirect(url('project',['id'=>$projectId]));

        case 'upload_library_file':
            $file=$_FILES['library_file']??null;$effectiveMax=effective_project_upload_limit_bytes($config);
            if(!$file || (int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('آپلود فایل انجام نشد: '.upload_error_message((int)($file['error']??UPLOAD_ERR_NO_FILE)),'error');redirect(url('files'));}
            $original=safe_filename((string)$file['name']);$size=(int)($file['size']??0);if($size<=0||$size>$effectiveMax){flash('حجم فایل معتبر نیست یا از سقف مجاز بیشتر است.','error');redirect(url('files'));}
            if(!is_uploaded_file((string)$file['tmp_name'])){flash('فایل موقت آپلود معتبر نیست.','error');redirect(url('files'));}
            try{$info=validate_managed_upload((string)$file['tmp_name'],$original);$dir=ensure_upload_dir($config);}catch(Throwable $e){flash($e->getMessage(),'error');redirect(url('files'));}
            $stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;if(!@move_uploaded_file((string)$file['tmp_name'],$dest)){flash('انتقال فایل به فضای امن ناموفق بود.','error');redirect(url('files'));}@chmod($dest,0600);
            try{$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$original,$stored,$size,$info['ext'],$info['mime'],trim((string)($_POST['file_note']??'')),now(),now()]);}catch(Throwable $e){@unlink($dest);flash('ثبت فایل در دیتابیس ناموفق بود.','error');redirect(url('files'));}
            flash('فایل به «فایل‌های من» اضافه شد.');redirect(url('files'));

        case 'delete_library_file':
            $fileId=(int)($_POST['file_id']??0);$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$fileId,$uid]);$uf=$q->fetch();
            if($uf){$path=ensure_upload_dir($config).DIRECTORY_SEPARATOR.$uf['stored_name'];if(is_file($path))@unlink($path);$db->prepare('DELETE FROM user_files WHERE id=?')->execute([$fileId]);flash('فایل حذف شد.');}
            redirect(url('files'));


        case 'save_project_comment_settings':
            $projectId=(int)($_POST['project_id']??0);if(owned_row($db,'projects',$projectId,$uid)){$db->prepare('UPDATE projects SET allow_stage_comments=?,updated_at=? WHERE id=?')->execute([!empty($_POST['allow_stage_comments'])?1:0,now(),$projectId]);flash('تنظیمات کامنت مراحل ذخیره شد.');}redirect(url('project',['id'=>$projectId]));

        case 'stage_comment_status':
            $cid=(int)($_POST['comment_id']??0);$status=(string)($_POST['status']??'pending');if(!in_array($status,['pending','approved','rejected'],true))$status='pending';$q=$db->prepare('SELECT c.project_id FROM project_stage_comments c WHERE c.id=? AND c.user_id=?');$q->execute([$cid,$uid]);$pid=(int)$q->fetchColumn();if($pid){$db->prepare('UPDATE project_stage_comments SET status=?,updated_at=? WHERE id=? AND user_id=?')->execute([$status,now(),$cid,$uid]);flash('وضعیت نظر ذخیره شد.');redirect(url('project',['id'=>$pid]));}redirect(url('projects'));

        case 'delete_stage_comment':
            $cid=(int)($_POST['comment_id']??0);$q=$db->prepare('SELECT project_id FROM project_stage_comments WHERE id=? AND user_id=?');$q->execute([$cid,$uid]);$pid=(int)$q->fetchColumn();if($pid)$db->prepare('DELETE FROM project_stage_comments WHERE id=? AND user_id=?')->execute([$cid,$uid]);redirect($pid?url('project',['id'=>$pid]):url('projects'));

        case 'file_visibility':
            $source=(string)($_POST['source']??'library');$id=(int)($_POST['file_id']??0);$vis=(string)($_POST['visibility']??'private');if(!in_array($vis,['private','share','public'],true))$vis='private';$show=!empty($_POST['show_in_public_files'])?1:0;$token='';
            if($source==='project'){$q=$db->prepare('SELECT pf.*,p.user_id FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.id=?');$q->execute([$id]);$f=$q->fetch();if(!$f||(int)$f['user_id']!==$uid)redirect(url('files'));$token=(string)($f['share_token']??'');if($vis!=='private'&&$token==='')$token=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');$db->prepare('UPDATE project_files SET visibility=?,share_token=?,show_in_public_files=? WHERE id=?')->execute([$vis,$vis==='private'?'':$token,$vis==='public'?$show:0,$id]);}
            else{$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$id,$uid]);$f=$q->fetch();if(!$f)redirect(url('files'));$token=(string)($f['share_token']??'');if($vis!=='private'&&$token==='')$token=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');$db->prepare('UPDATE user_files SET visibility=?,share_token=?,show_in_public_files=?,updated_at=? WHERE id=? AND user_id=?')->execute([$vis,$vis==='private'?'':$token,$vis==='public'?$show:0,now(),$id,$uid]);}
            flash('وضعیت انتشار فایل ذخیره شد.');redirect(url('files'));

        case 'delete_project_file':
            $fileId=(int)($_POST['file_id']??0);
            $q=$db->prepare('SELECT pf.*,p.user_id FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.id=?');$q->execute([$fileId]);$pf=$q->fetch();
            if($pf && (int)$pf['user_id']===$uid){
                $path=ensure_upload_dir($config).DIRECTORY_SEPARATOR.$pf['stored_name']; if(is_file($path)) @unlink($path);
                $db->prepare('DELETE FROM project_files WHERE id=?')->execute([$fileId]); flash('فایل پروژه حذف شد.');
                redirect(url('project',['id'=>$pf['project_id']]));
            }
            redirect(url('projects'));

        case 'delete_project':
            $id=(int)$_POST['id'];if(professional_trash_entity($db,$uid,'project',$id)){$db->prepare('DELETE FROM projects WHERE id=?')->execute([$id]);flash('پروژه به سطل زباله منتقل شد؛ فایل‌های خصوصی برای امکان بازیابی نگه داشته شدند.');}redirect(url('projects'));

        case 'save_link':
            $id=(int)($_POST['id']??0); $title=trim($_POST['title']??'');
            $rawUrl=normalize_http_url($_POST['url']??'');
            $linkUrl=!empty($_POST['clean_tracking'])?strip_tracking_parameters($rawUrl):$rawUrl;
            $norm=normalized_link_url($linkUrl);
            $type=$_POST['link_type']??'website'; $folder=trim($_POST['folder']??''); $desc=trim($_POST['description']??''); $favicon=normalize_http_url($_POST['favicon_url']??'');
            $types=link_types($db,$uid); if(!array_key_exists($type,$types))$type='other';
            if($title==='' || $linkUrl===''){flash('عنوان و آدرس معتبر برای پیوند لازم است.','error');redirect(url($id?'link':'links',$id?['id'=>$id]:[]));}
            $dup=$db->prepare('SELECT id FROM links WHERE user_id=? AND normalized_url=? AND id<>? LIMIT 1');$dup->execute([$uid,$norm,$id]);$dupId=(int)$dup->fetchColumn();
            if($dupId){flash('این پیوند قبلاً ثبت شده است.','error');redirect(url('link',['id'=>$dupId]));}
            if($id && ($old=owned_row($db,'links',$id,$uid))) {
                professional_snapshot_entity($db,$uid,'link',$id);
                $changed=$norm!==($old['normalized_url']??'');
                $sql='UPDATE links SET title=?,url=?,normalized_url=?,link_type=?,folder=?,description=?,favicon_url=?,updated_at=?'.($changed?',health_status=\'unknown\',http_status=NULL,final_url=\'\',last_checked_at=NULL,failure_count=0,last_error=\'\'':'').' WHERE id=? AND user_id=?';
                $db->prepare($sql)->execute([$title,$linkUrl,$norm,$type,$folder,$desc,$favicon,now(),$id,$uid]);
            } else {
                $db->prepare('INSERT INTO links(user_id,title,url,normalized_url,link_type,folder,description,favicon_url,source,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$uid,$title,$linkUrl,$norm,$type,$folder,$desc,$favicon,'manual',now(),now()]);
                $id=(int)$db->lastInsertId();
            }
            ensure_link_folder($db,$uid,$folder);save_link_tags($db,$uid,$id,$_POST['tags']??'');
            flash('پیوند ذخیره شد.');redirect(url('link',['id'=>$id]));

        case 'toggle_link_favorite':
            $id=(int)($_POST['id']??0);if($r=owned_row($db,'links',$id,$uid))$db->prepare('UPDATE links SET is_favorite=?,updated_at=? WHERE id=?')->execute([$r['is_favorite']?0:1,now(),$id]);
            redirect($_SERVER['HTTP_REFERER']??url('links'));

        case 'delete_link':
            $id=(int)($_POST['id']??0);if(professional_trash_entity($db,$uid,'link',$id)){$db->prepare('DELETE FROM links WHERE id=?')->execute([$id]);flash('پیوند به سطل زباله منتقل شد.');}redirect(url('links'));

        case 'add_link_type':
            $label=trim($_POST['type_label']??'');$icon=trim($_POST['type_icon']??'')?:'◇';$key=slug_key($_POST['type_key']??$label);
            if($label===''){flash('نام نوع را وارد کن.','error');redirect(url('links'));}
            try{$db->prepare('INSERT INTO link_type_definitions(user_id,type_key,label,icon,is_system,created_at) VALUES(?,?,?,?,0,?)')->execute([$uid,$key,$label,text_substr($icon,0,3),now()]);flash('نوع پیوند جدید اضافه شد.');}
            catch(Throwable $e){flash('این نوع قبلاً وجود دارد.','error');}
            redirect(url('links'));

        case 'delete_link_type':
            $typeId=(int)($_POST['type_id']??0);
            $q=$db->prepare('SELECT * FROM link_type_definitions WHERE id=? AND user_id=?');$q->execute([$typeId,$uid]);$typeRow=$q->fetch();
            if($typeRow){$db->prepare("UPDATE links SET link_type='other',updated_at=? WHERE user_id=? AND link_type=?")->execute([now(),$uid,$typeRow['type_key']]);$db->prepare('DELETE FROM link_type_definitions WHERE id=?')->execute([$typeId]);flash('نوع حذف شد و پیوندهایش به «سایر» منتقل شدند.');}
            redirect(url('links'));


        case 'save_link_type':
            ensure_user_link_types($db,$uid);$typeId=(int)($_POST['type_id']??0);$label=trim((string)($_POST['type_label']??''));$icon=trim((string)($_POST['type_icon']??''))?:'◇';if($typeId&&$label!=='')$db->prepare('UPDATE link_type_definitions SET label=?,icon=? WHERE id=? AND user_id=?')->execute([$label,text_substr($icon,0,3),$typeId,$uid]);redirect(url('links'));
        case 'save_link_folder':
            $fid=(int)($_POST['folder_id']??0);$name=trim((string)($_POST['folder_name']??''));if($fid&&$name!==''){$q=$db->prepare('SELECT name FROM link_folder_definitions WHERE id=? AND user_id=?');$q->execute([$fid,$uid]);$old=$q->fetchColumn();if($old){$db->prepare('UPDATE link_folder_definitions SET name=?,updated_at=? WHERE id=?')->execute([$name,now(),$fid]);$db->prepare('UPDATE links SET folder=?,updated_at=? WHERE user_id=? AND folder=?')->execute([$name,now(),$uid,$old]);}}elseif($name!=='')ensure_link_folder($db,$uid,$name);redirect(url('links'));
        case 'delete_link_folder':
            $fid=(int)($_POST['folder_id']??0);$q=$db->prepare('SELECT name FROM link_folder_definitions WHERE id=? AND user_id=?');$q->execute([$fid,$uid]);$old=$q->fetchColumn();if($old){$db->prepare("UPDATE links SET folder='',updated_at=? WHERE user_id=? AND folder=?")->execute([now(),$uid,$old]);$db->prepare('DELETE FROM link_folder_definitions WHERE id=?')->execute([$fid]);}redirect(url('links'));

        case 'import_bookmarks':
            $file=$_FILES['bookmarks_file']??null; $maxBytes=max(1,(int)($config['max_bookmarks_file_mb']??16))*1024*1024;
            if(!$file || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || (int)($file['size']??0)>$maxBytes){flash('فایل JSON یا HTML معتبر انتخاب کن.','error');redirect(url('links'));}
            $contents=(string)@file_get_contents($file['tmp_name']); if($contents===''){flash('فایل بوک‌مارک قابل خواندن نیست.','error');redirect(url('links'));}
            try{$parsed=parse_bookmark_file($contents,(string)($file['name']??''));}
            catch(Throwable $e){flash('خواندن فایل ناموفق بود: '.$e->getMessage(),'error');redirect(url('links'));}
            $analysisOnly=($_POST['import_mode']??'import')==='analyze';
            $report=import_bookmark_items($db,$uid,$parsed['items'],$parsed['source'],[
                'preserve_folders'=>!empty($_POST['preserve_folders']),
                'folder_prefix'=>trim($_POST['folder_prefix']??''),
                'clean_tracking'=>!empty($_POST['clean_tracking']),
                'auto_classify'=>!empty($_POST['auto_classify']),
                'analysis_only'=>$analysisOnly,
            ]);
            $_SESSION['import_report']=$report;
            if($analysisOnly) flash('تحلیل فایل انجام شد؛ چیزی وارد نشد.');
            else flash($report['new'].' پیوند جدید وارد شد؛ '.$report['duplicates'].' مورد تکراری رد شد و '.$report['tracking_cleaned'].' URL پاک‌سازی شد.');
            redirect(url('links'));

        case 'organize_links':
            $r=organize_existing_links($db,$uid);flash($r['updated'].' پیوند بررسی شد؛ '.$r['tracking'].' URL پاک‌سازی و '.$r['classified'].' مورد دسته‌بندی خودکار شد.');redirect(url('links'));

        case 'merge_duplicate_links':
            $removed=merge_duplicate_links($db,$uid);flash($removed.' پیوند تکراری ادغام/حذف شد.');redirect(url('links'));

        case 'check_single_link':
            $id=(int)($_POST['id']??0);$r=owned_row($db,'links',$id,$uid);
            if($r){$result=check_link_health((string)$r['url'],(int)($config['link_health_timeout']??6));$status=apply_link_health_result($db,$uid,$id,$result);$meta=link_health_meta($status);flash('وضعیت پیوند: '.$meta[0].(($result['http_status']??0)?' (HTTP '.(int)$result['http_status'].')':''));redirect(url('link',['id'=>$id]));}
            redirect(url('links'));

        case 'check_links_health':
            if(!function_exists('curl_init')){flash('برای بررسی سلامت پیوندها باید افزونه PHP cURL روی هاست فعال باشد.','error');redirect(url('links'));}
            $limit=max(1,min((int)($_POST['limit']??($config['link_health_batch']??10)),25));$scope=$_POST['scope']??'next';
            $where='user_id=?';$params=[$uid];
            if($scope==='problems')$where.=" AND health_status IN ('broken','warning','dead')";
            elseif($scope==='unknown')$where.=" AND health_status='unknown'";
            elseif($scope==='redirected')$where.=" AND health_status='redirected'";
            $q=$db->prepare("SELECT id,url FROM links WHERE $where ORDER BY CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END,last_checked_at ASC,id ASC LIMIT $limit");$q->execute($params);$batch=$q->fetchAll();
            $summary=[];foreach($batch as $row){$result=check_link_health((string)$row['url'],(int)($config['link_health_timeout']??6));$status=apply_link_health_result($db,$uid,(int)$row['id'],$result);$summary[$status]=($summary[$status]??0)+1;}
            $parts=[];foreach($summary as $st=>$count){$parts[]=(link_health_meta($st)[0]).': '.$count;}flash(count($batch).' پیوند بررسی شد'.($parts?' — '.implode('، ',$parts):''));redirect(url('links'));

        case 'update_link_from_redirect':
            $id=(int)($_POST['id']??0);$r=owned_row($db,'links',$id,$uid);
            if($r && !empty($r['final_url'])){$new=strip_tracking_parameters((string)$r['final_url']);$db->prepare("UPDATE links SET url=?,normalized_url=?,final_url='',health_status='unknown',http_status=NULL,last_checked_at=NULL,failure_count=0,last_error='',updated_at=? WHERE id=? AND user_id=?")->execute([$new,normalized_link_url($new),now(),$id,$uid]);flash('آدرس پیوند به مقصد جدید به‌روزرسانی شد.');}
            redirect(url('link',['id'=>$id]));

        case 'delete_dead_links':
            $q=$db->prepare("SELECT COUNT(*) FROM links WHERE user_id=? AND health_status='dead' AND failure_count>=3");$q->execute([$uid]);$count=(int)$q->fetchColumn();
            $db->prepare("DELETE FROM links WHERE user_id=? AND health_status='dead' AND failure_count>=3")->execute([$uid]);flash($count.' پیوند غیرفعال حذف شد.');redirect(url('links'));

        case 'link_template_to_project':
            $projectId=(int)($_POST['project_id']??0);$templateId=(int)($_POST['template_id']??0);
            if(owned_row($db,'projects',$projectId,$uid) && owned_row($db,'workflow_templates',$templateId,$uid)){
                $db->prepare('UPDATE workflow_templates SET project_id=?,updated_at=? WHERE id=? AND user_id=?')->execute([$projectId,now(),$templateId,$uid]);
                flash('قالب به پروژه مرتبط شد.');
            }
            redirect(url('project',['id'=>$projectId]));

        case 'unlink_template_from_project':
            $projectId=(int)($_POST['project_id']??0);$templateId=(int)($_POST['template_id']??0);
            if(owned_row($db,'projects',$projectId,$uid) && owned_row($db,'workflow_templates',$templateId,$uid)){
                $db->prepare('UPDATE workflow_templates SET project_id=NULL,updated_at=? WHERE id=? AND user_id=? AND project_id=?')->execute([now(),$templateId,$uid,$projectId]);
                flash('ارتباط قالب با پروژه حذف شد.');
            }
            redirect(url('project',['id'=>$projectId]));

        case 'link_checklist_to_project':
            $projectId=(int)($_POST['project_id']??0);$checklistId=(int)($_POST['checklist_id']??0);
            if(owned_row($db,'projects',$projectId,$uid) && owned_row($db,'checklists',$checklistId,$uid)){
                $db->prepare('UPDATE checklists SET project_id=?,updated_at=? WHERE id=? AND user_id=?')->execute([$projectId,now(),$checklistId,$uid]);
                flash('چک‌لیست به پروژه مرتبط شد.');
            }
            redirect(url('project',['id'=>$projectId]));

        case 'unlink_checklist_from_project':
            $projectId=(int)($_POST['project_id']??0);$checklistId=(int)($_POST['checklist_id']??0);
            if(owned_row($db,'projects',$projectId,$uid) && owned_row($db,'checklists',$checklistId,$uid)){
                $db->prepare('UPDATE checklists SET project_id=NULL,updated_at=? WHERE id=? AND user_id=? AND project_id=?')->execute([now(),$checklistId,$uid,$projectId]);
                flash('ارتباط چک‌لیست با پروژه حذف شد.');
            }
            redirect(url('project',['id'=>$projectId]));

        case 'save_template':
            $id=(int)($_POST['id']??0); $title=trim($_POST['title']??'') ?: 'قالب بدون عنوان'; $desc=trim($_POST['description']??'');$projectId=(int)($_POST['project_id']??0);if($projectId&&!owned_row($db,'projects',$projectId,$uid))$projectId=0;$mode=(string)($_POST['template_mode']??'stages');if(!in_array($mode,['stages','checklist'],true))$mode='stages';
            if($id && owned_row($db,'workflow_templates',$id,$uid)) { professional_snapshot_entity($db,$uid,'template',$id); $db->prepare('UPDATE workflow_templates SET title=?,description=?,project_id=?,template_mode=?,updated_at=? WHERE id=? AND user_id=?')->execute([$title,$desc,$projectId?:null,$mode,now(),$id,$uid]); }
            else { $db->prepare('INSERT INTO workflow_templates(user_id,title,description,project_id,template_mode,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$uid,$title,$desc,$projectId?:null,$mode,now(),now()]); $id=(int)$db->lastInsertId(); }
            redirect(url('template',['id'=>$id]));

        case 'add_template_stage':
            $templateId=(int)$_POST['template_id']; $parentStageId=max(0,(int)($_POST['parent_stage_id']??0)); $title=trim($_POST['title']??''); $desc=trim($_POST['description']??''); $linkUrl=normalize_http_url($_POST['link_url']??'');
            if($title!=='' && owned_row($db,'workflow_templates',$templateId,$uid)) {
                if($parentStageId){$pq=$db->prepare('SELECT id FROM workflow_template_stages WHERE id=? AND template_id=?');$pq->execute([$parentStageId,$templateId]);if(!$pq->fetchColumn())$parentStageId=0;}
                $s=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM workflow_template_stages WHERE template_id=? AND COALESCE(parent_stage_id,0)=?'); $s->execute([$templateId,$parentStageId]);
                $db->prepare('INSERT INTO workflow_template_stages(template_id,parent_stage_id,title,description,link_url,position) VALUES(?,?,?,?,?,?)')->execute([$templateId,$parentStageId?:null,$title,$desc,$linkUrl,(int)$s->fetchColumn()]);
                $db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$templateId]);
                if($parentStageId)recalc_template_parent_completion($db,$parentStageId);sync_template_applications($db,$templateId);
            }
            redirect(url('template',['id'=>$templateId]));

        case 'edit_template_stage':
            $stageId=(int)($_POST['stage_id']??0); $title=trim($_POST['title']??''); $desc=trim($_POST['description']??''); $linkUrl=normalize_http_url($_POST['link_url']??'');
            $s=$db->prepare('SELECT wts.template_id,wt.user_id FROM workflow_template_stages wts JOIN workflow_templates wt ON wt.id=wts.template_id WHERE wts.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid && $title!=='') {
                $db->prepare('UPDATE workflow_template_stages SET title=?,description=?,link_url=? WHERE id=?')->execute([$title,$desc,$linkUrl,$stageId]);
                sync_template_stage_to_project_items($db,$stageId);
                sync_template_applications($db,(int)$stage['template_id']);
                $db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$stage['template_id']]);
                flash('مرحله قالب ویرایش شد.');
            }
            redirect(url('template',['id'=>$stage['template_id'] ?? 0]));

        case 'toggle_template_stage':
            $stageId=(int)($_POST['stage_id']??0);$q=$db->prepare('SELECT wts.*,wt.user_id FROM workflow_template_stages wts JOIN workflow_templates wt ON wt.id=wts.template_id WHERE wts.id=?');$q->execute([$stageId]);$st=$q->fetch();if($st&&(int)$st['user_id']===$uid){$done=!empty($st['is_done'])?0:1;$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done,$done?now():null,$stageId]);sync_template_stage_to_project_items($db,$stageId);recalc_template_parent_completion($db,$stageId);sync_template_applications($db,(int)$st['template_id']);$db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$st['template_id']]);}redirect(url('template',['id'=>$st['template_id']??0]));

        case 'delete_template_stage':
            $stageId=(int)$_POST['stage_id'];
            $s=$db->prepare('SELECT wts.template_id,wt.user_id FROM workflow_template_stages wts JOIN workflow_templates wt ON wt.id=wts.template_id WHERE wts.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid) { $pq=$db->prepare('SELECT parent_stage_id FROM workflow_template_stages WHERE id=?');$pq->execute([$stageId]);$parent=(int)$pq->fetchColumn();$db->prepare('DELETE FROM workflow_template_stages WHERE id=?')->execute([$stageId]); if($parent)recalc_template_parent_completion($db,$parent); sync_template_applications($db,(int)$stage['template_id']); }
            redirect(url('template',['id'=>$stage['template_id'] ?? 0]));

        case 'create_project_from_template':
            flash('ساخت پروژه از قالب حذف شده است؛ قالب را از داخل یک مرحله پروژه اعمال کن.','error');
            redirect(url('templates'));

        case 'apply_template_to_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$templateId=(int)($_POST['template_id']??0);
            $q=$db->prepare('SELECT ps.id,ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$stage=$q->fetch();
            $tpl=owned_row($db,'workflow_templates',$templateId,$uid);
            if($stage && (int)$stage['user_id']===$uid && $tpl){
                $db->prepare('DELETE FROM project_stage_template_items WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('DELETE FROM project_stage_checklist_items WHERE stage_id=?')->execute([$stageId]);$db->prepare('DELETE FROM project_stage_checklist_links WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('INSERT OR REPLACE INTO project_stage_template_links(project_id,stage_id,template_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([(int)$stage['project_id'],$stageId,$templateId,now(),now()]);
                $q=$db->prepare('SELECT * FROM workflow_template_stages WHERE template_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$q->execute([$templateId]);
                $ins=$db->prepare('INSERT INTO project_stage_template_items(project_id,stage_id,template_id,template_stage_id,parent_template_stage_id,title,description,link_url,position,is_done,completed_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                foreach($q as$it){$done=!empty($it['is_done'])?1:0;$ins->execute([(int)$stage['project_id'],$stageId,$templateId,(int)$it['id'],(int)($it['parent_stage_id']??0)?:null,$it['title'],$it['description']??'',$it['link_url']??'',(int)$it['position'],$done,$done?($it['completed_at']??now()):null,now(),now()]);}
                recalc_project_stage_completion($db,$stageId);flash('قالب به این مرحله اضافه شد.');
                redirect(url('project',['id'=>(int)$stage['project_id']]));
            }
            redirect(url('projects'));

        case 'apply_checklist_to_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$checklistId=(int)($_POST['checklist_id']??0);
            $q=$db->prepare('SELECT ps.id,ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$stage=$q->fetch();
            $checklist=owned_row($db,'checklists',$checklistId,$uid);
            if($stage && (int)$stage['user_id']===$uid && $checklist){
                $db->prepare('DELETE FROM project_stage_template_items WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('DELETE FROM project_stage_template_links WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('DELETE FROM project_stage_checklist_items WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('INSERT OR REPLACE INTO project_stage_checklist_links(project_id,stage_id,checklist_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([(int)$stage['project_id'],$stageId,$checklistId,now(),now()]);
                ensure_project_stage_checklist_sync($db,$stageId);
                recalc_project_stage_completion($db,$stageId);flash('چک‌لیست به این مرحله اضافه شد.');
                redirect(url('project',['id'=>(int)$stage['project_id']]));
            }
            redirect(url('projects'));

        case 'toggle_project_template_item':
            $itemId=(int)($_POST['item_id']??0);
            $q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_template_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();
            if($it && (int)$it['user_id']===$uid){$done=!empty($it['is_done'])?0:1;if(!empty($it['sync_enabled']) && !empty($it['template_stage_id'])){$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done,$done?now():null,(int)$it['template_stage_id']]);sync_template_stage_to_project_items($db,(int)$it['template_stage_id']);sync_template_applications($db,(int)$it['template_id']);}else{$db->prepare('UPDATE project_stage_template_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$done?now():null,now(),$itemId]);}recalc_project_stage_completion($db,(int)$it['stage_id']);redirect(url('project',['id'=>(int)$it['project_id']]));}
            redirect(url('projects'));

        case 'detach_project_template_item':
            $itemId=(int)($_POST['item_id']??0);
            $q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_template_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();
            if($it && (int)$it['user_id']===$uid){sync_project_template_item_from_source($db,$itemId);if(!empty($it['template_stage_id']))copy_entity_media_links($db,'template_stage',(int)$it['template_stage_id'],'project_template_item',$itemId);$db->prepare('UPDATE project_stage_template_items SET sync_enabled=0,updated_at=? WHERE id=?')->execute([now(),$itemId]);flash('همگام‌سازی این زیرمرحله با قالب قطع شد.');redirect(url('project',['id'=>(int)$it['project_id']]));}
            redirect(url('projects'));

        case 'reconnect_project_template_item':
            $itemId=(int)($_POST['item_id']??0);
            $q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_template_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();
            if($it && (int)$it['user_id']===$uid && !empty($it['template_stage_id'])){$db->prepare('UPDATE project_stage_template_items SET sync_enabled=1,updated_at=? WHERE id=?')->execute([now(),$itemId]);sync_template_stage_to_project_items($db,(int)$it['template_stage_id']);flash('همگام‌سازی این زیرمرحله دوباره فعال شد.');redirect(url('project',['id'=>(int)$it['project_id']]));}
            redirect(url('projects'));

        case 'toggle_project_checklist_item':
            $itemId=(int)($_POST['item_id']??0);$q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_checklist_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();
            if($it&&(int)$it['user_id']===$uid){$done=!empty($it['is_done'])?0:1;if(!empty($it['sync_enabled'])&&!empty($it['checklist_item_id'])){$db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$done?now():null,now(),(int)$it['checklist_item_id']]);recalc_checklist_item_completion($db,(int)$it['checklist_item_id']);sync_checklist_completion($db,(int)$it['checklist_id']);sync_checklist_applications($db,(int)$it['checklist_id']);}else{$db->prepare('UPDATE project_stage_checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$done?now():null,now(),$itemId]);}recalc_project_stage_completion($db,(int)$it['stage_id']);redirect(url('project',['id'=>(int)$it['project_id']]));}redirect(url('projects'));
        case 'detach_project_checklist_item':
            $itemId=(int)($_POST['item_id']??0);$q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_checklist_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();if($it&&(int)$it['user_id']===$uid){snapshot_project_checklist_item($db,$itemId);if(!empty($it['checklist_item_id']))copy_entity_media_links($db,'checklist_item',(int)$it['checklist_item_id'],'project_checklist_item',$itemId);$db->prepare('UPDATE project_stage_checklist_items SET sync_enabled=0,updated_at=? WHERE id=?')->execute([now(),$itemId]);redirect(url('project',['id'=>(int)$it['project_id']]));}redirect(url('projects'));
        case 'reconnect_project_checklist_item':
            $itemId=(int)($_POST['item_id']??0);$q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_checklist_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();if($it&&(int)$it['user_id']===$uid){$db->prepare('UPDATE project_stage_checklist_items SET sync_enabled=1,updated_at=? WHERE id=?')->execute([now(),$itemId]);ensure_project_stage_checklist_sync($db,(int)$it['stage_id']);redirect(url('project',['id'=>(int)$it['project_id']]));}redirect(url('projects'));

        case 'attach_template_file':
            $templateId=(int)($_POST['template_id']??0);$fileId=(int)($_POST['file_id']??0);
            if(owned_row($db,'workflow_templates',$templateId,$uid)){ $q=$db->prepare('SELECT id FROM user_files WHERE id=? AND user_id=?');$q->execute([$fileId,$uid]);if($q->fetchColumn())$db->prepare('INSERT OR IGNORE INTO template_file_links(template_id,file_id,created_at) VALUES(?,?,?)')->execute([$templateId,$fileId,now()]);}
            redirect(url('template',['id'=>$templateId]));

        case 'detach_template_file':
            $templateId=(int)($_POST['template_id']??0);$fileId=(int)($_POST['file_id']??0);if(owned_row($db,'workflow_templates',$templateId,$uid))$db->prepare('DELETE FROM template_file_links WHERE template_id=? AND file_id=?')->execute([$templateId,$fileId]);redirect(url('template',['id'=>$templateId]));

        case 'delete_template':
            $id=(int)$_POST['id'];if(professional_trash_entity($db,$uid,'template',$id)){$db->prepare('DELETE FROM workflow_templates WHERE id=?')->execute([$id]);flash('قالب به سطل زباله منتقل شد.');}redirect(url('templates'));

        case 'restore_trash':
            $trashId=(int)($_POST['trash_id']??0);[$ok,$msg]=professional_restore_trash($db,$uid,$trashId);flash($msg,$ok?'success':'error');redirect(url('archive'));

        case 'purge_trash':
            $trashId=(int)($_POST['trash_id']??0);$q=$db->prepare('SELECT * FROM trash_bin WHERE id=? AND user_id=?');$q->execute([$trashId,$uid]);$tr=$q->fetch();if($tr){$db->prepare('DELETE FROM trash_bin WHERE id=? AND user_id=?')->execute([$trashId,$uid]);flash('Snapshot برای همیشه حذف شد.');}redirect(url('archive'));

        case 'bulk_action':
            $type=(string)($_POST['entity_type']??'');$operation=(string)($_POST['operation']??'');$ids=array_values(array_unique(array_filter(array_map('intval',$_POST['ids']??[]),fn($v)=>$v>0)));$cfg=professional_entity_config($type);$done=0;
            if(!$cfg||!$ids){flash('موردی برای عملیات گروهی انتخاب نشده است.','error');redirect(url('bulk',['type'=>$type]));}
            [$table]=$cfg;
            foreach($ids as$id){if(!owned_row($db,$table,$id,$uid))continue;if($operation==='archive'&&in_array($type,['note','checklist','project'],true)){$db->prepare("UPDATE $table SET is_archived=1,updated_at=? WHERE id=? AND user_id=?")->execute([now(),$id,$uid]);$done++;continue;}if($operation==='trash'&&professional_trash_entity($db,$uid,$type,$id)){$db->prepare("DELETE FROM $table WHERE id=? AND user_id=?")->execute([$id,$uid]);$done++;}}
            flash(fa_digits($done).' مورد پردازش شد.');redirect(url('bulk',['type'=>$type]));

        case 'create_backup':
            [$ok,$msg]=professional_create_backup($db,$config);flash($ok?'Backup امن ساخته شد: '.$msg:$msg,$ok?'success':'error');redirect(url('settings'));

        case 'delete_backup':
            $name=(string)($_POST['backup_name']??'');$ok=professional_delete_backup($config,$name);flash($ok?'Backup حذف شد.':'فایل Backup پیدا نشد.',$ok?'success':'error');redirect(url('settings'));

        case 'add_stage_dependency':
            $stageId=(int)($_POST['stage_id']??0);$depends=(int)($_POST['depends_on_stage_id']??0);
            $q=$db->prepare('SELECT a.project_id,p.user_id FROM project_stages a JOIN projects p ON p.id=a.project_id WHERE a.id=?');$q->execute([$stageId]);$a=$q->fetch();
            $q=$db->prepare('SELECT project_id FROM project_stages WHERE id=?');$q->execute([$depends]);$depProject=(int)$q->fetchColumn();
            if($a&&(int)$a['user_id']===$uid&&$stageId!==$depends&&$depProject===(int)$a['project_id']){$db->prepare('INSERT OR IGNORE INTO project_stage_dependencies(stage_id,depends_on_stage_id,created_at) VALUES(?,?,?)')->execute([$stageId,$depends,now()]);professional_log($db,$uid,'dependency.add','وابستگی مرحله اضافه شد.',(int)$a['project_id'],'stage',$stageId);flash('وابستگی مرحله اضافه شد.');redirect(url('project',['id'=>(int)$a['project_id']]));}
            flash('وابستگی معتبر نیست.','error');redirect(url('projects'));

        case 'delete_stage_dependency':
            $stageId=(int)($_POST['stage_id']??0);$depends=(int)($_POST['depends_on_stage_id']??0);$q=$db->prepare('SELECT a.project_id,p.user_id FROM project_stages a JOIN projects p ON p.id=a.project_id WHERE a.id=?');$q->execute([$stageId]);$a=$q->fetch();if($a&&(int)$a['user_id']===$uid){$db->prepare('DELETE FROM project_stage_dependencies WHERE stage_id=? AND depends_on_stage_id=?')->execute([$stageId,$depends]);flash('وابستگی حذف شد.');redirect(url('project',['id'=>(int)$a['project_id']]));}redirect(url('projects'));

        case 'restore_entity_version':
            $vid=(int)($_POST['version_id']??0);$q=$db->prepare('SELECT * FROM entity_versions WHERE id=? AND user_id=?');$q->execute([$vid,$uid]);$v=$q->fetch();if(!$v){flash('نسخه پیدا نشد.','error');redirect(url('settings'));}
            $snap=json_decode((string)$v['snapshot_json'],true);$entity=$snap['entity']??null;$cfg=professional_entity_config((string)$v['entity_type']);if(!$cfg||!is_array($entity)){flash('Snapshot معتبر نیست.','error');redirect(url('settings'));}
            [$table]=$cfg;$id=(int)$v['entity_id'];$current=owned_row($db,$table,$id,$uid);if(!$current){flash('موجودیت اصلی دیگر وجود ندارد؛ Restore خودکار انجام نشد.','error');redirect(url('settings'));}
            professional_snapshot_entity($db,$uid,(string)$v['entity_type'],$id);
            $allowed=array_values(array_intersect(array_keys($current),array_keys($entity)));$allowed=array_values(array_filter($allowed,fn($c)=>!in_array($c,['id','user_id','created_at'],true)));if($allowed){$sets=implode(',',array_map(fn($c)=>$c.'=?',$allowed));$vals=array_map(fn($c)=>$entity[$c]??null,$allowed);$vals[]=$id;$vals[]=$uid;$db->prepare("UPDATE $table SET $sets WHERE id=? AND user_id=?")->execute($vals);}flash('نسخه انتخاب‌شده بازگردانی شد.');redirect(url('settings'));

        case 'share_enable':
        case 'share_regenerate':
        case 'share_update':
        case 'share_disable':
            $type=(string)($_POST['entity_type']??''); $entityId=(int)($_POST['entity_id']??0);
            if(!share_entity_owned($db,$uid,$type,$entityId)) redirect(url('dashboard'));
            $row=public_share_row($db,$uid,$type,$entityId);
            if($action==='share_disable') {
                if($row) $db->prepare('UPDATE public_shares SET is_active=0,updated_at=? WHERE id=?')->execute([now(),$row['id']]);
                flash('لینک عمومی غیرفعال شد.');
            } else {
                $expiryInput=trim((string)($_POST['expires_jalali']??''));
                $expiryDate=$expiryInput!=='' ? normalize_jalali_or_gregorian_date($expiryInput) : '';
                $expiresAt=$expiryDate!=='' ? $expiryDate.' 23:59:59' : null;
                $token=($action==='share_regenerate' || !$row || (int)($row['is_active']??0)!==1) ? make_share_token() : (string)$row['token'];
                $allowFeedback=!empty($_POST['allow_feedback'])?1:0;
                if($row) {
                    $db->prepare('UPDATE public_shares SET token=?,is_active=1,expires_at=?,allow_feedback=?,updated_at=? WHERE id=?')->execute([$token,$expiresAt,$allowFeedback,now(),$row['id']]);
                } else {
                    $db->prepare('INSERT INTO public_shares(user_id,entity_type,entity_id,token,is_active,expires_at,allow_feedback,created_at,updated_at) VALUES(?,?,?,?,1,?,?,?,?)')->execute([$uid,$type,$entityId,$token,$expiresAt,$allowFeedback,now(),now()]);
                }
                flash($action==='share_regenerate'?'لینک عمومی جدید ساخته شد و لینک قبلی باطل شد.':'تنظیمات لینک عمومی ذخیره شد.');
            }
            redirect(share_back_url($type,$entityId));

        case 'public_listing_save':
            $type=(string)($_POST['entity_type']??'');$entityId=(int)($_POST['entity_id']??0);
            if(!public_listing_owned($db,$uid,$type,$entityId)) redirect(url('dashboard'));
            $entity=public_entity_row($db,$type,$entityId,$uid);$row=public_listing_row($db,$uid,$type,$entityId);
            $isPublic=!empty($_POST['is_public'])?1:0;$showHome=($isPublic&&!empty($_POST['show_on_home'])&&in_array($type,['project','note','link'],true))?1:0;$allow=!empty($_POST['allow_feedback'])?1:0;
            $desired=trim((string)($_POST['public_slug']??''));
            $slug=public_unique_slug($db,$type,$desired,(string)($entity['title']??''),$entityId,(int)($row['id']??0));
            if($row){$db->prepare('UPDATE public_listings SET public_slug=?,is_public=?,show_on_home=?,allow_feedback=?,updated_at=? WHERE id=?')->execute([$slug,$isPublic,$showHome,$allow,now(),$row['id']]);}
            else{$db->prepare('INSERT INTO public_listings(user_id,entity_type,entity_id,public_slug,is_public,show_on_home,allow_feedback,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$type,$entityId,$slug,$isPublic,$showHome,$allow,now(),now()]);}
            flash($isPublic?'انتشار عمومی ذخیره شد.':'این مورد خصوصی ماند و از بخش عمومی نمایش داده نمی‌شود.');
            redirect(share_back_url($type,$entityId));

        case 'public_section_save':
            $type=(string)($_POST['entity_type']??'');
            if(!in_array($type,['note','project','link'],true)) redirect(url('dashboard'));
            $mode=(string)($_POST['publish_mode']??'individual');
            if(!in_array($mode,['individual','all','categories'],true)) $mode='individual';
            $showHome=!empty($_POST['show_on_home'])?1:0;
            $section=public_section_settings_row($db,$uid,$type);
            if($section){
                $db->prepare('UPDATE public_section_settings SET publish_mode=?,show_on_home=?,updated_at=? WHERE id=?')->execute([$mode,$showHome,now(),$section['id']]);
            } else {
                $db->prepare('INSERT INTO public_section_settings(user_id,entity_type,publish_mode,show_on_home,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$type,$mode,$showHome,now(),now()]);
            }
            $db->prepare('DELETE FROM public_section_categories WHERE user_id=? AND entity_type=?')->execute([$uid,$type]);
            if($mode==='categories'){
                $ins=$db->prepare('INSERT OR IGNORE INTO public_section_categories(user_id,entity_type,category_key,created_at) VALUES(?,?,?,?)');
                foreach((array)($_POST['public_categories']??[]) as $cat){
                    $cat=normalize_content_category((string)$cat);
                    if($cat!=='') $ins->execute([$uid,$type,$cat,now()]);
                }
            }
            flash('تنظیمات انتشار عمومی این بخش ذخیره شد.');
            redirect(url($type==='note'?'notes':($type==='project'?'projects':'links')));


        case 'link_suggestion_approve':
            $sid=(int)($_POST['suggestion_id']??0);$q=$db->prepare('SELECT * FROM public_link_suggestions WHERE id=? AND user_id=?');$q->execute([$sid,$uid]);$r=$q->fetch();
            if($r){$dup=$db->prepare('SELECT id FROM links WHERE user_id=? AND normalized_url=? LIMIT 1');$dup->execute([$uid,$r['normalized_url']]);$linkId=(int)$dup->fetchColumn();if(!$linkId){$types=link_types($db,$uid);$type=array_key_exists($r['link_type'],$types)?$r['link_type']:'other';$db->prepare('INSERT INTO links(user_id,title,url,normalized_url,link_type,folder,description,favicon_url,source,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$uid,$r['title'],$r['url'],$r['normalized_url'],$type,$r['folder'],$r['description'],$r['favicon_url'],'public-suggestion',now(),now()]);$linkId=(int)$db->lastInsertId();save_link_tags($db,$uid,$linkId,(string)$r['tags']);}$db->prepare('UPDATE public_link_suggestions SET status="approved",registered_link_id=?,updated_at=? WHERE id=?')->execute([$linkId,now(),$sid]);flash('پیوند تأیید و ثبت شد.');}
            redirect(url('feedback'));

        case 'link_suggestion_status':
            $sid=(int)($_POST['suggestion_id']??0);$status=(string)($_POST['status']??'reviewed');if(!in_array($status,['new','reviewed','rejected','approved'],true))$status='reviewed';$db->prepare('UPDATE public_link_suggestions SET status=?,updated_at=? WHERE id=? AND user_id=?')->execute([$status,now(),$sid,$uid]);redirect(url('feedback'));

        case 'link_suggestion_delete':
            $sid=(int)($_POST['suggestion_id']??0);$db->prepare('DELETE FROM public_link_suggestions WHERE id=? AND user_id=?')->execute([$sid,$uid]);flash('پیشنهاد پیوند حذف شد.');redirect(url('feedback'));

        case 'feedback_status':
            $fid=(int)($_POST['feedback_id']??0);$status=(string)($_POST['status']??'reviewed');
            if(!in_array($status,['new','reviewed','approved','rejected','applied'],true))$status='reviewed';
            $db->prepare('UPDATE public_feedback SET status=?,updated_at=? WHERE id=? AND user_id=?')->execute([$status,now(),$fid,$uid]);
            redirect(url('feedback'));

        case 'feedback_delete':
            $fid=(int)($_POST['feedback_id']??0);$db->prepare('DELETE FROM public_feedback WHERE id=? AND user_id=?')->execute([$fid,$uid]);
            flash('پیشنهاد حذف شد.');redirect(url('feedback'));

        case 'save_profile':
            $displayName = trim($_POST['display_name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            if ($displayName === '' || text_len($username) < 3) {
                flash('نام نمایشی و نام کاربری معتبر وارد کن.', 'error');
                redirect(url('settings'));
            }
            try {
                $db->prepare('UPDATE users SET display_name=?,username=? WHERE id=?')->execute([$displayName,$username,$uid]);
                $_SESSION['user']['display_name'] = $displayName;
                $_SESSION['user']['username'] = $username;
                flash('مشخصات حساب ذخیره شد.');
            } catch (Throwable $e) {
                flash('این نام کاربری قبلاً استفاده شده است.', 'error');
            }
            redirect(url('settings'));

        case 'change_password':
            $current = (string)($_POST['current_password'] ?? '');
            $new = (string)($_POST['new_password'] ?? '');
            $confirm = (string)($_POST['confirm_password'] ?? '');
            $stmt = $db->prepare('SELECT password_hash FROM users WHERE id=?');
            $stmt->execute([$uid]);
            $hash = (string)$stmt->fetchColumn();
            if (!password_verify($current, $hash)) {
                flash('رمز عبور فعلی درست نیست.', 'error');
            } elseif (text_len($new) < 8) {
                flash('رمز جدید باید حداقل ۸ کاراکتر باشد.', 'error');
            } elseif (!hash_equals($new, $confirm)) {
                flash('تکرار رمز عبور با رمز جدید یکسان نیست.', 'error');
            } else {
                $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT),$uid]);
                session_regenerate_id(true);
                flash('رمز عبور با موفقیت تغییر کرد.');
            }
            redirect(url('settings'));
    }
}

if ($page === 'setup') render_setup($db, $config);
if ($page === 'login') render_login($db, $config);
if ($page === 'home') render_public_home($db,$config);
if ($page === 'public-projects') render_public_collection($db,$config,'project');
if ($page === 'public-notes') render_public_collection($db,$config,'note');
if ($page === 'public-links') render_public_collection($db,$config,'link');
if ($page === 'public-files') render_public_files($db,$config);
if ($page === 'public-item') render_public_item($db,$config,(string)($_GET['type']??''),trim((string)($_GET['slug']??'')));
if ($page === 'share') render_public_share($db,trim((string)($_GET['token']??'')),$config);

$user = require_auth();
$uid = (int)$user['id'];
render_app_start($config, $user, $page);

switch ($page) {
    case 'dashboard': render_dashboard($db,$uid); break;
    case 'notes': render_notes($db,$uid); break;
    case 'note': render_note($db,$uid,request_int('id')); break;
    case 'checklists': render_checklists($db,$uid); break;
    case 'checklist': render_checklist($db,$uid,request_int('id')); break;
    case 'projects': render_projects($db,$uid); break;
    case 'project': render_project($db,$uid,request_int('id'),$config); break;
    case 'links': render_links($db,$uid); break;
    case 'link': render_link($db,$uid,request_int('id')); break;
    case 'files': render_files($db,$uid,$config); break;
    case 'link-cleanup': render_link_cleanup($db,$uid); break;
    case 'templates': render_templates($db,$uid); break;
    case 'template': render_template($db,$uid,request_int('id')); break;
    case 'search': render_search($db,$uid,trim($_GET['q']??'')); break;
    case 'archive': render_archive($db,$uid); break;
    case 'bulk': render_bulk($db,$uid); break;
    case 'settings': render_settings($db,$uid,$config); break;
    case 'feedback': render_feedback_center($db,$uid); break;
    default: render_dashboard($db,$uid);
}
render_app_end();

function render_head(string $title, array $config, bool $app=false): void {
    $appName=e($config['app_name']??'دفتر من');
    $assetVersion=e(trim((string)@file_get_contents(__DIR__.'/VERSION')) ?: '1');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="theme-color" content="#f5f6f8"><title>'.e($title).' — '.$appName.'</title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/app-icon.svg" type="image/svg+xml"><link rel="stylesheet" href="assets/css/app.css?v='.$assetVersion.'"><script>try{if(localStorage.getItem("theme")==="dark")document.documentElement.dataset.theme="dark";document.documentElement.dataset.palette=localStorage.getItem("palette")||"indigo"}catch(e){}</script></head><body class="'.($app?'app-body':'auth-body').'">';
}

function render_share_panel(PDO $db,int $uid,string $type,int $entityId,string $label='این مورد'): void {
    $share=public_share_row($db,$uid,$type,$entityId);
    $isActive=$share && (int)$share['is_active']===1;
    $isExpired=$isActive && !empty($share['expires_at']) && strtotime((string)$share['expires_at']) < time();
    $allowFeedback=$share && (int)($share['allow_feedback']??0)===1;
    $key='share-'.$type.'-'.$entityId;
    echo '<details class="panel collapsible-panel share-panel" data-collapse-key="'.e($key).'"><summary class="collapse-summary"><div><h3>اشتراک با لینک</h3><p class="muted">لینک خصوصی و غیرقابل‌فهرست؛ فقط کسی که URL را دارد می‌تواند ببیند.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content">';
    if(!$share || !$isActive){
        echo '<div class="share-private-state"><span class="share-status private">● خصوصی</span><p class="muted">هیچ لینک اشتراکی فعالی برای '.e($label).' وجود ندارد.</p></div><form method="post" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="share_enable"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$entityId.'"><label>تاریخ انقضا <small class="muted">اختیاری — شمسی</small><input name="expires_jalali" data-jalali-date inputmode="numeric" placeholder="مثلاً 1405/06/31"></label><label class="check-line"><input type="checkbox" name="allow_feedback" value="1"> اجازه ارسال پیشنهاد / بازخورد</label><button class="btn primary">ساخت لینک اشتراکی</button></form>';
    } else {
        $url=public_share_url((string)$share['token']);
        echo '<div class="share-active-head"><span class="share-status '.($isExpired?'expired':'active').'">● '.($isExpired?'منقضی شده':'فعال').'</span><small>'.(int)$share['view_count'].' بازدید'.(!empty($share['last_viewed_at'])?' · آخرین '.e(fa_date($share['last_viewed_at'])):'').'</small></div><div class="share-url-box"><code>'.e($url).'</code><button type="button" class="btn mini copy-direct" data-copy-value="'.e($url).'">⧉ کپی لینک</button>'.(!$isExpired?'<a class="btn mini ghost" href="'.e($url).'" target="_blank" rel="noopener noreferrer">↗ مشاهده</a>':'').'</div><p class="muted mini-copy">این لینک در صفحه اصلی و فهرست‌های عمومی نمایش داده نمی‌شود. اطلاعات حساس پروژه و فایل‌های خصوصی هم منتشر نمی‌شوند.</p><form method="post" class="share-settings-row share-settings-extended">'.csrf_field().'<input type="hidden" name="action" value="share_update"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$entityId.'"><label>انقضا (شمسی)<input name="expires_jalali" data-jalali-date inputmode="numeric" value="'.e(jalali_date_only($share['expires_at']??'')).'" placeholder="بدون انقضا"></label><label class="check-line share-feedback-check"><input type="checkbox" name="allow_feedback" value="1" '.($allowFeedback?'checked':'').'> دریافت پیشنهاد از بازدیدکننده</label><button class="btn ghost">ذخیره تنظیمات</button></form><div class="share-actions"><form method="post" onsubmit="return confirm(\'لینک فعلی باطل و لینک جدید ساخته شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="share_regenerate"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$entityId.'"><input type="hidden" name="expires_jalali" value="'.e(jalali_date_only($share['expires_at']??'')).'"><input type="hidden" name="allow_feedback" value="'.($allowFeedback?'1':'0').'"><button class="btn ghost">↻ ساخت لینک جدید</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="share_disable"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$entityId.'"><button class="btn danger">غیرفعال‌کردن</button></form></div>';
    }
    echo '</div></details>';
}


function render_public_stage_subitems(PDO $db,int $stageId,string|int $parentNo,bool $shareContext=false,string $shareToken=''): string {
    ensure_project_stage_template_sync($db,$stageId);ensure_project_stage_checklist_sync($db,$stageId);
    $rows=[];
    $q=$db->prepare("SELECT psi.id,psi.template_stage_id,psi.sync_enabled,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.parent_stage_id ELSE psi.parent_template_stage_id END parent_template_stage_id,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.title ELSE psi.title END title,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.description ELSE psi.description END description,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.link_url ELSE psi.link_url END link_url,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.is_done ELSE psi.is_done END is_done,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.completed_at ELSE psi.completed_at END completed_at,CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.position ELSE psi.position END position,'template' source_kind FROM project_stage_template_items psi LEFT JOIN workflow_template_stages wts ON wts.id=psi.template_stage_id WHERE psi.stage_id=? ORDER BY position,psi.id");$q->execute([$stageId]);$tpl=$q->fetchAll();
    if($tpl){$srcToItem=[];foreach($tpl as$r)if(!empty($r['template_stage_id']))$srcToItem[(int)$r['template_stage_id']]=(int)$r['id'];$input=[];foreach($tpl as$r){$r['parent_stage_id']=!empty($r['parent_template_stage_id'])?($srcToItem[(int)$r['parent_template_stage_id']]??0):0;$input[]=$r;}foreach(project_stage_tree_rows($input) as$r){$r['_sub_number']=$r['_stage_number'];$r['_sub_depth']=$r['_stage_depth'];$rows[]=$r;}}
    else{$q=$db->prepare("SELECT pci.id,pci.sync_enabled,pci.checklist_item_id,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.parent_item_id ELSE pci.parent_checklist_item_id END parent_checklist_item_id,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.content ELSE pci.title END title,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.description ELSE pci.description END description,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.link_url ELSE pci.link_url END link_url,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.is_done ELSE pci.is_done END is_done,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.completed_at ELSE pci.completed_at END completed_at,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.position ELSE pci.position END position,'checklist' source_kind FROM project_stage_checklist_items pci LEFT JOIN checklist_items ci ON ci.id=pci.checklist_item_id WHERE pci.stage_id=? ORDER BY position,pci.id");$q->execute([$stageId]);$cl=$q->fetchAll();if($cl){$srcToItem=[];foreach($cl as$r)if(!empty($r['checklist_item_id']))$srcToItem[(int)$r['checklist_item_id']]=(int)$r['id'];$input=[];foreach($cl as$r){$r['parent_stage_id']=!empty($r['parent_checklist_item_id'])?($srcToItem[(int)$r['parent_checklist_item_id']]??0):0;$input[]=$r;}foreach(project_stage_tree_rows($input) as$r){$r['_sub_number']=$r['_stage_number'];$r['_sub_depth']=$r['_stage_depth'];$rows[]=$r;}}}
    if(!$rows)return '';$html='<div class="public-template-substages">';foreach($rows as$r){$num=$parentNo.'-'.($r['_sub_number']??'1');$depth=(int)($r['_sub_depth']??0);$html.='<div class="public-template-substage '.(!empty($r['is_done'])?'done':'pending').'" data-source="'.e($r['source_kind']).'" style="--sub-depth:'.$depth.'"><span>'.e(fa_digits($num)).'</span><div><b>'.e($r['title']).'</b>'.(!empty($r['description'])?'<p>'.nl2br(e($r['description'])).'</p>':'').(!empty($r['link_url'])?'<a class="inline-resource-link" href="'.e($r['link_url']).'" target="_blank" rel="noopener noreferrer">↗ '.e($r['link_url']).'</a>':'').(!empty($r['completed_at'])?'<small class="public-completion-time">انجام: '.e(fa_digits(fa_date($r['completed_at']))).'</small>':'').(($r['source_kind']==='template')?render_entity_media_public($db,(!empty($r['sync_enabled'])&&!empty($r['template_stage_id']))?'template_stage':'project_template_item',(!empty($r['sync_enabled'])&&!empty($r['template_stage_id']))?(int)$r['template_stage_id']:(int)$r['id'],$shareContext,$shareToken):render_entity_media_public($db,(!empty($r['sync_enabled'])&&!empty($r['checklist_item_id']))?'checklist_item':'project_checklist_item',(!empty($r['sync_enabled'])&&!empty($r['checklist_item_id']))?(int)$r['checklist_item_id']:(int)$r['id'],$shareContext,$shareToken)).'</div><em>'.(!empty($r['is_done'])?'✓':'').'</em></div>';}$html.='</div>';return $html;
}
function render_public_stage_template_items(PDO $db,int $stageId,string|int $parentNo,bool $shareContext=true,string $shareToken=''): string { return render_public_stage_subitems($db,$stageId,$parentNo,$shareContext,$shareToken); }

function render_public_project_supplements(PDO $db,int $projectId,?int $stageId=null): string {
    if($stageId===null){$q=$db->prepare('SELECT * FROM project_supplemental_notes WHERE project_id=? AND stage_id IS NULL AND show_public=1 ORDER BY position,id');$q->execute([$projectId]);}
    else{$q=$db->prepare('SELECT * FROM project_supplemental_notes WHERE project_id=? AND stage_id=? AND show_public=1 ORDER BY position,id');$q->execute([$projectId,$stageId]);}
    $rows=$q->fetchAll();if(!$rows)return '';$html='<div class="public-supplements">';foreach($rows as$sn){$html.='<aside class="public-supplement"><b>'.e($sn['title']).'</b>'.($sn['body']!==''?'<p>'.nl2br(e($sn['body'])).'</p>':'').(!empty($sn['link_url'])?'<a href="'.e($sn['link_url']).'" target="_blank" rel="noopener noreferrer">↗ پیوند مرتبط</a>':'').render_entity_media_public($db,'project_supplement',(int)$sn['id']).'</aside>';}$html.='</div>';return $html;
}

function render_public_share(PDO $db,string $token,array $config): never {
    $share=null;
    if($token!==''){
        $q=$db->prepare('SELECT * FROM public_shares WHERE token=? AND is_active=1 LIMIT 1');$q->execute([$token]);$share=$q->fetch()?:null;
    }
    if(!$share || (!empty($share['expires_at']) && strtotime((string)$share['expires_at']) < time())){
        http_response_code(404); header('X-Robots-Tag: noindex, nofollow, noarchive'); public_render_head('لینک در دسترس نیست',$config,true);public_render_header($config);
        echo '<main class="public-item-shell"><section class="public-empty-state"><div class="brand-mark">◆</div><h1>این لینک در دسترس نیست</h1><p>لینک ممکن است غیرفعال، منقضی یا دوباره ساخته شده باشد.</p></section></main>'; public_render_end();
    }
    $map=share_entity_types(); $table=$map[$share['entity_type']]??'';
    if($table===''){http_response_code(404);exit;}
    $q=$db->prepare('SELECT * FROM '.$table.' WHERE id=? AND user_id=?');$q->execute([(int)$share['entity_id'],(int)$share['user_id']]);$entity=$q->fetch();
    if(!$entity){http_response_code(404);exit;}
    $db->prepare('UPDATE public_shares SET view_count=view_count+1,last_viewed_at=? WHERE id=?')->execute([now(),$share['id']]);
    header('X-Robots-Tag: noindex, nofollow, noarchive'); public_render_head((string)$entity['title'],$config,true);public_render_header($config);
    $flash=take_flash();
    echo '<main class="public-item-shell"><article class="public-content-card shared-content-card"><div class="shared-page-label"><span class="badge">اشتراک با لینک · فقط خواندنی</span></div>';
    if($flash)echo '<div class="flash '.$flash['type'].'">'.e($flash['message']).'</div>';
    $type=(string)$share['entity_type'];
    if($type==='note'){
        echo '<p class="eyebrow">یادداشت اشتراکی</p><h1>'.e($entity['title']).'</h1><div class="public-meta">ثبت '.e(fa_date($entity['created_at'])).' · آخرین ویرایش '.e(fa_date($entity['updated_at'])).'</div><div class="public-note-body">'.note_body_html((string)$entity['body']).'</div>'.render_entity_media_public($db,'note',(int)$entity['id'],true,$token);
    } elseif($type==='checklist'){
        [$done,$total,$pct]=checklist_progress($db,(int)$entity['id']);
        echo '<p class="eyebrow">چک‌لیست اشتراکی</p><h1>'.e($entity['title']).'</h1>'.($entity['description']!==''?'<p class="public-lead">'.nl2br(e($entity['description'])).'</p>':'').'<div class="public-meta">ثبت '.e(fa_date($entity['created_at'])).($entity['completed_at']?' · انجام '.e(fa_date($entity['completed_at'])):'').' · '.$pct.'٪</div><div class="progress-bar large"><i style="width:'.$pct.'%"></i></div><div class="public-checklist">'.render_entity_media_public($db,'checklist',(int)$entity['id'],true,$token);
        $iq=$db->prepare('SELECT * FROM checklist_items WHERE checklist_id=? ORDER BY COALESCE(parent_item_id,0),position,id');$iq->execute([$entity['id']]);$shareItems=checklist_item_tree_rows($iq->fetchAll());
        foreach($shareItems as $i){$depth=(int)($i['_stage_depth']??0);$num=(string)($i['_stage_number']??'1');echo '<div class="public-task '.($i['is_done']?'done':'').'" style="--check-depth:'.$depth.'"><span class="public-check">'.($i['is_done']?'✓':'').'</span><div><b>'.fa_digits($num).' · '.e($i['content']).'</b>'.(!empty($i['description'])?'<p>'.nl2br(e($i['description'])).'</p>':'').'<small>ثبت '.e(fa_date($i['created_at'])).($i['completed_at']?' · انجام '.e(fa_date($i['completed_at'])):'').'</small>'.render_entity_media_public($db,'checklist_item',(int)$i['id'],true,$token).'</div></div>'; }
        if($total===0)echo '<div class="empty small">موردی ثبت نشده است.</div>'; echo '</div>';
    } elseif($type==='project'){
        [$done,$total,$pct]=project_progress($db,(int)$entity['id']);
        $status=['planning'=>'در برنامه‌ریزی','active'=>'در حال انجام','paused'=>'متوقف','maintenance'=>'پشتیبانی','done'=>'تکمیل'][$entity['status']]??$entity['status'];
        echo '<p class="eyebrow">پروژه اشتراکی</p><div class="title-with-type"><span class="project-type-icon">'.e(project_type_icon($entity['project_type']??'other')).'</span><div><h1>'.e($entity['title']).'</h1><p class="muted">'.e(project_type_label($entity['project_type']??'other')).' · '.e($status).'</p></div></div>'.($entity['description']!==''?'<p class="public-lead">'.nl2br(e($entity['description'])).'</p>':'').'<div class="public-project-progress"><strong>'.fa_digits($pct).'٪</strong><span>'.fa_digits($done).' از '.fa_digits($total).' مرحله</span></div><div class="progress-bar large"><i style="width:'.$pct.'%"></i></div>'.render_public_project_supplements($db,(int)$entity['id'],null).'<div class="public-stages">';
        $sq=$db->prepare('SELECT * FROM project_stages WHERE project_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$sq->execute([$entity['id']]);$shareStages=project_stage_tree_rows($sq->fetchAll());
        foreach($shareStages as $st){$num=(string)($st['_stage_number']??'1');$depth=(int)($st['_stage_depth']??0);echo '<div class="public-stage '.($depth>0?'child-stage ':'').($st['is_done']?'done':'pending').'" tabindex="0" style="--stage-depth:'.$depth.'"><span>'.fa_digits($num).'</span><div><b>'.e($st['title']).'</b>'.($st['description']!==''?'<p>'.nl2br(e($st['description'])).'</p>':'').(!empty($st['completed_at'])?'<small class="public-completion-time">انجام: '.e(fa_digits(fa_date($st['completed_at']))).'</small>':'').render_entity_media_public($db,'project_stage',(int)$st['id'],true,$token).render_public_project_supplements($db,(int)$entity['id'],(int)$st['id']).render_public_stage_notes($db,(int)$st['id']).render_public_stage_template_items($db,(int)$st['id'],$num,true,$token).render_public_stage_comments($db,$entity,$st,'share',$token).'</div><em class="stage-state-mark">'.($st['is_done']?'✓':'').'</em><small class="stage-state-hint '.($st['is_done']?'is-done':'is-pending').'">'.($st['is_done']?'این مرحله انجام شده است':'این مرحله انجام نشده است').'</small></div>';}
        if($total===0)echo '<div class="empty small">مرحله‌ای ثبت نشده است.</div>';echo '</div>';
    }
    echo public_feedback_form('share',$token,$type,(int)($share['allow_feedback']??0)===1).'<footer class="public-share-footer">این صفحه با یک لینک اشتراکی خصوصی نمایش داده شده و در فهرست عمومی سایت قرار نمی‌گیرد.</footer></article></main>';
    public_render_end();
}

function render_setup(PDO $db,array $config): never {
    if(user_count($db)>0) redirect('login.php');
    render_head('راه‌اندازی',$config); $flash=take_flash();
    echo '<main class="auth-shell"><section class="auth-card"><div class="brand-mark">◆</div><h1>ساخت دفتر شخصی</h1><p class="muted">یک حساب مدیر بساز. رمز عبور فقط به‌صورت Hash ذخیره می‌شود.</p>';
    if($flash) echo '<div class="flash '.$flash['type'].'">'.e($flash['message']).'</div>';
    echo '<form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="setup"><label>نام نمایشی<input name="display_name" required autocomplete="name" placeholder="مثلاً حسین"></label><label>نام کاربری<input name="username" required minlength="3" autocomplete="username" placeholder="username"></label><label>رمز عبور<input type="password" name="password" required minlength="8" autocomplete="new-password" placeholder="حداقل ۸ کاراکتر"></label><button class="btn primary" type="submit">ساخت و ورود</button></form></section></main></body></html>'; exit;
}

function render_login(PDO $db,array $config): never {
    if(user_count($db)===0) redirect('index.php?page=setup');
    if(current_user()) redirect(url('dashboard'));
    render_head('ورود',$config); $flash=take_flash();
    echo '<main class="auth-shell"><section class="auth-card"><div class="brand-mark">◆</div><h1>'.e($config['app_name']).'</h1><p class="muted">ورود به فضای شخصی</p>';
    if($flash) echo '<div class="flash '.$flash['type'].'">'.e($flash['message']).'</div>';
    echo '<form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="login"><label>نام کاربری<input name="username" required autocomplete="username"></label><label>رمز عبور<input type="password" name="password" required autocomplete="current-password"></label><button class="btn primary" type="submit">ورود</button><a class="btn ghost" href="index.php">→ بازگشت به صفحه عمومی</a></form></section></main></body></html>'; exit;
}

function render_app_start(array $config,array $user,string $page): void {
    render_head(page_title($page),$config,true); $flash=take_flash();
    echo '<div class="app-shell"><aside class="sidebar"><a class="brand" href="'.url('dashboard').'"><span class="brand-mark small">◆</span><span>'.e($config['app_name']).'</span></a><nav>';
    $items=[['dashboard','خانه','⌂'],['notes','یادداشت‌ها','✎'],['checklists','چک‌لیست‌ها','✓'],['projects','پروژه‌ها','▣'],['links','پیوندها','↗'],['files','فایل‌های من','⇩'],['templates','مراحل / قالب‌ها','⌘'],['feedback','پیشنهادها','◇'],['archive','آرشیو','▤'],['bulk','مدیریت گروهی','☷']];
    foreach($items as [$p,$label,$icon]) { $active=($page===$p || ($p==='notes'&&$page==='note') || ($p==='checklists'&&$page==='checklist') || ($p==='projects'&&$page==='project') || ($p==='templates'&&$page==='template') || ($p==='links'&&in_array($page,['link','link-cleanup'],true)))?'active':''; echo '<a class="nav-item '.$active.'" href="'.url($p).'"><span>'.$icon.'</span><b>'.$label.'</b></a>'; }
    echo '</nav><div class="sidebar-bottom"><a class="nav-item" href="index.php"><span>◫</span><b>صفحه عمومی</b></a><a class="nav-item '.($page==='settings'?'active':'').'" href="'.url('settings').'"><span>⚙</span><b>تنظیمات</b></a><button class="nav-item theme-toggle" type="button" data-theme-toggle><span>◐</span><b>حالت شب</b></button><form method="post">'.csrf_field().'<input type="hidden" name="action" value="logout"><button class="nav-item danger-link" type="submit"><span>↪</span><b>خروج</b></button></form></div></aside><main class="main"><header class="topbar"><button class="icon-btn mobile-menu" data-menu-toggle>☰</button><form class="search" action="index.php" method="get"><input type="hidden" name="page" value="search"><span>⌕</span><input name="q" placeholder="جست‌وجو در همه‌چیز…" value="'.e($_GET['q']??'').'"></form><div class="user-chip"><span class="avatar">'.e(text_substr($user['display_name'],0,1)).'</span><span>'.e($user['display_name']).'</span></div></header><div class="content">';
    if($flash) echo '<div class="flash '.$flash['type'].'">'.e($flash['message']).'</div>';
}

function render_app_end(): void { $v=e(trim((string)@file_get_contents(__DIR__.'/VERSION')) ?: '1'); echo '</div></main></div><script>window.CSRF="'.e(csrf_token()).'";</script><script src="assets/js/app.js?v='.$v.'"></script><script>if("serviceWorker" in navigator){window.addEventListener("load",()=>navigator.serviceWorker.register("sw.js").catch(()=>{}));}</script></body></html>'; }
function page_title(string $p): string { return ['dashboard'=>'خانه','notes'=>'یادداشت‌ها','note'=>'یادداشت','checklists'=>'چک‌لیست‌ها','checklist'=>'چک‌لیست','projects'=>'پروژه‌ها','project'=>'پروژه','links'=>'پیوندها','link'=>'پیوند','files'=>'فایل‌های من','link-cleanup'=>'پاک‌سازی پیوندها','templates'=>'قالب‌ها','template'=>'قالب مراحل','search'=>'جست‌وجو','archive'=>'آرشیو','bulk'=>'مدیریت گروهی','settings'=>'تنظیمات','feedback'=>'پیشنهادها'][$p]??'دفتر من'; }

function render_dashboard(PDO $db,int $uid): void {
    $projects=$db->prepare('SELECT * FROM projects WHERE user_id=? AND is_archived=0 ORDER BY updated_at DESC LIMIT 10');$projects->execute([$uid]);$projects=$projects->fetchAll();
    $links=$db->prepare('SELECT * FROM links WHERE user_id=? ORDER BY updated_at DESC LIMIT 10');$links->execute([$uid]);$links=$links->fetchAll();
    $notes=$db->prepare('SELECT * FROM notes WHERE user_id=? AND is_archived=0 ORDER BY updated_at DESC LIMIT 10');$notes->execute([$uid]);$notes=$notes->fetchAll();
    $checks=$db->prepare('SELECT * FROM checklists WHERE user_id=? AND is_archived=0 ORDER BY updated_at DESC LIMIT 10');$checks->execute([$uid]);$checks=$checks->fetchAll();
    echo '<div class="page-head dashboard-today"><div><p class="eyebrow">امروز</p><h1>کارهای امروز — '.e(jalali_today_label()).'</h1></div><div class="head-actions quick-create"><button type="button" class="btn primary" data-quick-create>＋ ایجاد جدید</button><div class="quick-create-menu"><a href="'.url('note').'">✎ یادداشت</a><a href="'.url('checklist').'">✓ چک‌لیست</a><a href="'.url('project').'">▣ پروژه</a><a href="'.url('link').'">↗ پیوند</a></div></div></div>';
    $today=date('Y-m-d');$rem=[];
    foreach([['project','SELECT id,title,reminder_at FROM projects WHERE user_id=? AND is_archived=0 AND reminder_at IS NOT NULL AND date(reminder_at)<=? ORDER BY reminder_at LIMIT 20'],['checklist','SELECT id,title,reminder_at FROM checklists WHERE user_id=? AND is_archived=0 AND reminder_at IS NOT NULL AND date(reminder_at)<=? ORDER BY reminder_at LIMIT 20']] as[$kind,$sql]){$q=$db->prepare($sql);$q->execute([$uid,$today]);foreach($q as$r){$r['_kind']=$kind;$rem[]=$r;}}
    $q=$db->prepare('SELECT ps.id,ps.project_id,ps.title,ps.reminder_at,p.title project_title FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE p.user_id=? AND p.is_archived=0 AND ps.is_done=0 AND ps.reminder_at IS NOT NULL AND date(ps.reminder_at)<=? ORDER BY ps.reminder_at LIMIT 20');$q->execute([$uid,$today]);foreach($q as$r){$r['_kind']='stage';$rem[]=$r;}
    $q=$db->prepare('SELECT ci.id,ci.checklist_id,ci.content title,ci.reminder_at,c.title checklist_title FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE c.user_id=? AND c.is_archived=0 AND ci.is_done=0 AND ci.reminder_at IS NOT NULL AND date(ci.reminder_at)<=? ORDER BY ci.reminder_at LIMIT 20');$q->execute([$uid,$today]);foreach($q as$r){$r['_kind']='item';$rem[]=$r;}
    usort($rem,static fn($a,$b)=>strcmp((string)$a['reminder_at'],(string)$b['reminder_at']));
    if($rem){echo '<section class="today-reminders"><div class="section-head"><div><h2>یادآوری‌های امروز</h2></div><span class="badge">'.fa_digits(count($rem)).'</span></div><div class="reminder-list">';foreach($rem as$r){$time=fa_digits(date('H:i',strtotime($r['reminder_at'])));$kind=$r['_kind'];$href=$kind==='project'?url('project',['id'=>$r['id']]):($kind==='checklist'?url('checklist',['id'=>$r['id']]):($kind==='stage'?url('project',['id'=>$r['project_id']]):url('checklist',['id'=>$r['checklist_id']])));$sub=$kind==='stage'?('مرحله پروژه · '.$r['project_title']):($kind==='item'?('مورد چک‌لیست · '.$r['checklist_title']):($kind==='project'?'پروژه':'چک‌لیست'));echo '<a href="'.$href.'" class="reminder-row"><time>'.$time.'</time><div><b>'.e($r['title']).'</b><small>'.e($sub).'</small></div><span>←</span></a>';}echo '</div></section>';}
    echo '<div class="dashboard-sections">';
    echo '<section class="dashboard-panel"><div class="section-head"><h2>پروژه‌ها</h2><a class="muted" href="'.url('projects').'">همه ←</a></div><div class="dashboard-list">';if(!$projects)echo '<div class="empty small">پروژه‌ای نیست.</div>';foreach($projects as$r){[$d,$t,$pct]=project_progress($db,(int)$r['id']);echo '<a class="dashboard-row" href="'.url('project',['id'=>$r['id']]).'"><div class="grow"><b>'.e($r['title']).'</b><small>'.fa_digits($d).' از '.fa_digits($t).' مرحله</small></div><em>'.fa_digits($pct).'٪</em></a>';}echo '</div></section>';
    echo '<section class="dashboard-panel"><div class="section-head"><h2>پیوندها</h2><a class="muted" href="'.url('links').'">همه ←</a></div><div class="dashboard-list">';foreach($links as$r){echo '<a class="dashboard-row" href="go.php?id='.$r['id'].'" target="_blank"><div class="grow"><b>'.e($r['title']).'</b><small>'.e(parse_url($r['url'],PHP_URL_HOST)?:$r['url']).'</small></div><em>'.fa_digits((int)$r['click_count']).'↗</em></a>';}echo '</div></section>';
    echo '<section class="dashboard-panel"><div class="section-head"><h2>یادداشت‌ها</h2><a class="muted" href="'.url('notes').'">همه ←</a></div><div class="dashboard-list">';foreach($notes as$r)echo '<a class="dashboard-row" href="'.url('note',['id'=>$r['id']]).'"><div class="grow"><b>'.e($r['title']).'</b><small>'.e(fa_digits(jalali_date_only($r['updated_at']))).'</small></div><span>←</span></a>';echo '</div></section>';
    echo '<section class="dashboard-panel"><div class="section-head"><h2>چک‌لیست‌ها</h2><a class="muted" href="'.url('checklists').'">همه ←</a></div><div class="dashboard-list">';foreach($checks as$r){[$d,$t,$pct]=checklist_progress($db,(int)$r['id']);echo '<a class="dashboard-row" href="'.url('checklist',['id'=>$r['id']]).'"><div class="grow"><b>'.e($r['title']).'</b><small>'.fa_digits($d).' از '.fa_digits($t).' مورد</small></div><em>'.fa_digits($pct).'٪</em></a>';}echo '</div></section></div>';
}

function render_notes(PDO $db,int $uid): void {
    $cat=isset($_GET['cat']) ? normalize_content_category((string)$_GET['cat']) : '';
    $sql='SELECT * FROM notes WHERE user_id=? AND is_archived=0';$params=[$uid];if($cat!==''){$sql.=' AND category=?';$params[]=$cat;}$sql.=' ORDER BY is_pinned DESC,updated_at DESC';
    $q=$db->prepare($sql);$q->execute($params);$rows=$q->fetchAll();$managed=user_note_categories($db,$uid);
    $counts=[];$cq=$db->prepare('SELECT category,COUNT(*) total FROM notes WHERE user_id=? AND is_archived=0 GROUP BY category');$cq->execute([$uid]);foreach($cq as$c)$counts[(string)$c['category']]=(int)$c['total'];
    echo '<div class="page-head compact"><div><p class="eyebrow">Notes</p><h1>یادداشت‌ها</h1><p class="muted">دسته‌بندی‌ها را خودت بساز و مدیریت کن؛ رسانه‌ها از کتابخانه «فایل‌های من» به یادداشت وصل می‌شوند.</p></div><a class="btn primary" href="'.url('note').'">＋ یادداشت جدید</a></div>';
    render_public_section_panel($db,$uid,'note');
    echo '<details class="panel collapsible-panel note-category-manager" data-collapse-key="note-categories"><summary class="collapse-summary"><div><h2>دسته‌بندی‌های یادداشت</h2><p class="muted">ساخت، تغییر نام و آرشیو دسته‌ها</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="save_note_category"><input name="name" placeholder="نام دسته جدید" required><button class="btn mini primary">افزودن دسته</button></form><div class="category-admin-list">';
    foreach($managed as$c){$name=(string)$c['name'];echo '<div class="category-admin-row"><form method="post" class="compact-form grow">'.csrf_field().'<input type="hidden" name="action" value="save_note_category"><input type="hidden" name="category_id" value="'.$c['id'].'"><input name="name" value="'.e($name).'" required><button class="btn mini ghost">ذخیره</button></form><span class="badge">'.fa_digits($counts[$name]??0).'</span><form method="post" onsubmit="return confirm(\'این دسته آرشیو شود؟ یادداشت‌ها حذف نمی‌شوند.\')">'.csrf_field().'<input type="hidden" name="action" value="archive_note_category"><input type="hidden" name="category_id" value="'.$c['id'].'"><button class="btn mini danger">آرشیو</button></form></div>';}
    echo '</div></div></details>';
    echo '<div class="category-filter"><a class="'.($cat===''?'active':'').'" href="'.url('notes').'">همه</a>';foreach($managed as$c){$name=(string)$c['name'];if(($counts[$name]??0)>0)echo '<a class="'.($cat===$name?'active':'').'" href="'.url('notes',['cat'=>$name]).'">'.e($name).' <small>'.fa_digits($counts[$name]).'</small></a>';}echo '</div><div class="card-grid">';
    if(!$rows)echo '<div class="empty wide">یادداشتی در این دسته وجود ندارد.</div>';
    foreach($rows as$n){$excerpt=text_substr(note_plain_text((string)$n['body']),0,150);echo '<article class="note-card '.($n['is_pinned']?'pinned':'').'"><div class="card-top"><span class="badge">'.e($n['category']?:'عمومی').'</span><form method="post">'.csrf_field().'<input type="hidden" name="action" value="toggle_note_pin"><input type="hidden" name="id" value="'.$n['id'].'"><button class="icon-btn" title="سنجاق">'.($n['is_pinned']?'◆':'◇').'</button></form></div><a href="'.url('note',['id'=>$n['id']]).'"><h3>'.e($n['title']).'</h3><p>'.e($excerpt?:'بدون متن').'</p></a><footer><time>'.e(fa_date($n['updated_at'])).'</time><span>ویرایش ←</span></footer></article>';}
    echo '</div>';
}
function render_note(PDO $db,int $uid,int $id): void {
    $n=$id?owned_row($db,'notes',$id,$uid):null;if($id&&!$n){echo '<div class="empty">یادداشت پیدا نشد.</div>';return;}$cats=user_note_categories($db,$uid);
    echo '<div class="page-head compact"><div><a class="back" href="'.url('notes').'">→ یادداشت‌ها</a><h1>'.($n?'ویرایش یادداشت':'یادداشت جدید').'</h1></div>';
    if($n)echo '<div class="head-actions"><form method="post" onsubmit="return confirm(\'به آرشیو منتقل شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="archive_note"><input type="hidden" name="id" value="'.$n['id'].'"><button class="btn ghost">آرشیو</button></form><form method="post" onsubmit="return confirm(\'این یادداشت برای همیشه حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_note"><input type="hidden" name="id" value="'.$n['id'].'"><button class="btn danger">حذف</button></form></div>';
    $bodyHtml=note_body_html((string)($n['body']??''));
    echo '</div><form method="post" class="editor-card rich-note-form">'.csrf_field().'<input type="hidden" name="action" value="save_note"><input type="hidden" name="id" value="'.($n['id']??0).'"><div class="note-meta-bar"><label>دسته‌بندی<select name="category">';$current=$n['category']??($cats[0]['name']??'عمومی');foreach($cats as$c)echo '<option value="'.e($c['name']).'" '.($current===$c['name']?'selected':'').'>'.e($c['name']).'</option>';echo '</select></label></div><input class="title-input" name="title" placeholder="عنوان یادداشت…" value="'.e($n['title']??'').'" autofocus><div class="rich-toolbar" role="toolbar"><button type="button" data-rich-cmd="bold"><b>B</b></button><button type="button" data-rich-cmd="italic"><i>I</i></button><button type="button" data-rich-block="h2">H2</button><button type="button" data-rich-block="h3">H3</button><button type="button" data-rich-cmd="insertUnorderedList">• لیست</button><button type="button" data-rich-cmd="insertOrderedList">1. لیست</button><button type="button" data-rich-block="blockquote">❝</button><button type="button" data-rich-link>↗ لینک</button><span></span><button type="button" data-rich-cmd="undo">↶</button><button type="button" data-rich-cmd="redo">↷</button><button type="button" data-rich-cmd="removeFormat">Tx</button></div><div class="rich-editor" contenteditable="true" data-placeholder="اینجا بنویس…">'.$bodyHtml.'</div><textarea class="rich-editor-source" name="body" aria-hidden="true">'.e($n['body']??'').'</textarea><div class="editor-footer"><span class="muted">ویرایشگر سبک · تصویر، صوت و ویدیو از فایل‌های من</span><button class="btn primary" type="submit">ذخیره یادداشت</button></div></form>';
    if($n){
        $mq=$db->prepare('SELECT nm.*,uf.original_name,uf.file_ext,uf.mime_type,uf.stored_name FROM note_media nm LEFT JOIN user_files uf ON uf.id=nm.user_file_id WHERE nm.note_id=? ORDER BY nm.position,nm.id');$mq->execute([$id]);$media=$mq->fetchAll();
        $fq=$db->prepare('SELECT id,original_name,file_ext,mime_type FROM user_files WHERE user_id=? ORDER BY created_at DESC LIMIT 250');$fq->execute([$uid]);$library=$fq->fetchAll();$manual=public_manual_files($GLOBALS['config']??[]);
        echo '<details class="panel collapsible-panel note-media-panel" data-collapse-key="note-media" open><summary class="collapse-summary"><div><h2>رسانه‌های یادداشت</h2><p class="muted">عکس، صوت و ویدیو از همان کتابخانه فایل‌ها استفاده می‌کنند.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><div class="note-media-grid">';
        if(!$media)echo '<div class="empty small">رسانه‌ای به این یادداشت وصل نشده.</div>';
        foreach($media as$m){$name=$m['user_file_id']?($m['original_name']??'فایل'):$m['public_filename'];$src=$m['user_file_id']?'public-file.php?token=':'public-file.php?manual='.rawurlencode((string)$m['public_filename']).'&inline=1';if($m['user_file_id']){$uq=$db->prepare('SELECT share_token,visibility FROM user_files WHERE id=?');$uq->execute([$m['user_file_id']]);$uf=$uq->fetch();$src=$uf&&$uf['share_token']?'public-file.php?token='.rawurlencode($uf['share_token']).'&inline=1':'download.php?source=library&id='.(int)$m['user_file_id'].'&inline=1';}
            echo '<article class="note-media-card"><div class="note-media-preview">';if($m['media_type']==='image')echo '<img src="'.e($src).'" alt="'.e($name).'">';elseif($m['media_type']==='audio')echo '<audio controls preload="metadata" src="'.e($src).'"></audio>';elseif($m['media_type']==='video')echo '<video controls preload="metadata" src="'.e($src).'"></video>';else echo '<span class="file-icon">'.e(managed_file_icon(pathinfo((string)$name,PATHINFO_EXTENSION))).'</span>';echo '</div><b>'.e($name).'</b>'.($m['caption']?'<p>'.e($m['caption']).'</p>':'').'<form method="post">'.csrf_field().'<input type="hidden" name="action" value="detach_note_media"><input type="hidden" name="media_id" value="'.$m['id'].'"><button class="btn mini danger">حذف از یادداشت</button></form></article>';}
        echo '</div><form method="post" class="panel nested-panel stack">'.csrf_field().'<input type="hidden" name="action" value="attach_note_media"><input type="hidden" name="note_id" value="'.$id.'"><label>فایل از «فایل‌های من»<select name="user_file_id"><option value="0">— انتخاب از کتابخانه —</option>';foreach($library as$f)echo '<option value="'.$f['id'].'">'.e($f['original_name']).'</option>';echo '</select></label><label>یا فایل عمومی پوشه files<select name="public_filename"><option value="">— انتخاب —</option>';foreach($manual as$f)echo '<option value="'.e($f['relative']).'">'.e($f['relative']).'</option>';echo '</select></label><label>توضیح/کپشن<input name="caption"></label><button class="btn primary">پیوست به یادداشت</button></form></div></details>';
        echo render_entity_media_manager($db,$uid,'note',(int)$n['id'],'رسانه و ویس یادداشت');
        render_share_panel($db,$uid,'note',(int)$n['id'],'این یادداشت');render_public_listing_panel($db,$uid,'note',(int)$n['id'],'این یادداشت');
    }
}
function render_checklists(PDO $db,int $uid): void {
    $s=$db->prepare('SELECT c.*,p.title project_title FROM checklists c LEFT JOIN projects p ON p.id=c.project_id WHERE c.user_id=? AND c.is_archived=0 ORDER BY c.updated_at DESC');$s->execute([$uid]);$rows=$s->fetchAll();
    echo '<div class="page-head compact"><div><p class="eyebrow">Checklist</p><h1>چک‌لیست‌ها</h1><p class="muted">هر چک‌لیست می‌تواند مستقل باشد یا به یک پروژه وصل شود.</p></div><a class="btn primary" href="'.url('checklist').'">＋ چک‌لیست جدید</a></div><div class="card-grid">';if(!$rows)echo '<div class="empty wide">اولین چک‌لیستت را بساز.</div>';
    foreach($rows as$c){[$d,$t,$pct]=checklist_progress($db,$c['id']);echo '<a class="progress-card checklist-card" href="'.url('checklist',['id'=>$c['id']]).'"><div class="progress-ring" style="--p:'.$pct.'"><span>'.fa_digits($pct).'٪</span></div><div class="grow"><div class="card-kickers">'.($c['project_title']?'<span class="badge">پروژه: '.e($c['project_title']).'</span>':'<span class="badge">مستقل</span>').($c['subject']?'<span class="badge">'.e($c['subject']).'</span>':'').'</div><h3>'.e($c['title']).'</h3><p>'.e($c['description']?:'بدون توضیح').'</p><div class="progress-bar"><i style="width:'.$pct.'%"></i></div><small>'.fa_digits($d).' از '.fa_digits($t).' انجام شده</small><div class="date-pair"><span>ثبت: '.e(fa_digits(jalali_date_only($c['created_at']))).'</span><span>انجام: '.e($c['completed_at']?fa_digits(jalali_date_only($c['completed_at'])):'—').'</span></div></div><span class="arrow">←</span></a>';}
    echo '</div>';
}
function render_checklist(PDO $db,int $uid,int $id): void {
    $c=$id?owned_row($db,'checklists',$id,$uid):null;$preProject=max(0,(int)($_GET['project_id']??0));$pq=$db->prepare('SELECT id,title FROM projects WHERE user_id=? AND is_archived=0 ORDER BY title');$pq->execute([$uid]);$projects=$pq->fetchAll();
    if(!$id){echo '<div class="page-head compact"><div><a class="back" href="'.url('checklists').'">→ چک‌لیست‌ها</a><h1>چک‌لیست جدید</h1></div></div><form method="post" class="panel form-panel">'.csrf_field().'<input type="hidden" name="action" value="save_checklist"><label>عنوان<input name="title" required autofocus></label><label>موضوع<input name="subject" placeholder="مثلاً انتشار، خرید، تست"></label><label>ارتباط با پروژه<select name="project_id"><option value="0">مستقل — بدون پروژه</option>';foreach($projects as$p)echo '<option value="'.$p['id'].'" '.($preProject===(int)$p['id']?'selected':'').'>'.e($p['title']).'</option>';echo '</select></label><label>توضیح<textarea name="description" rows="3"></textarea></label><button class="btn primary">ساخت چک‌لیست</button></form>';return;}
    if(!$c){echo '<div class="empty">چک‌لیست پیدا نشد.</div>';return;}[$d,$t,$pct]=checklist_progress($db,$id);$q=$db->prepare('SELECT * FROM checklist_items WHERE checklist_id=? ORDER BY COALESCE(parent_item_id,0),position,id');$q->execute([$id]);$items=checklist_item_tree_rows($q->fetchAll());
    echo '<div class="page-head compact"><div><a class="back" href="'.url('checklists').'">→ چک‌لیست‌ها</a><h1>'.e($c['title']).'</h1><p class="muted">'.fa_digits($d).' از '.fa_digits($t).' مورد انجام شده — '.fa_digits($pct).'٪</p><div class="entity-dates"><span>ثبت: '.e(fa_digits(fa_date($c['created_at']))).'</span><span>انجام: '.e($c['completed_at']?fa_digits(fa_date($c['completed_at'])):'هنوز انجام نشده').'</span>'.($c['reminder_at']?'<span>یادآوری: '.e(reminder_display($c['reminder_at'])).'</span>':'').'</div></div><div class="head-actions"><form method="post">'.csrf_field().'<input type="hidden" name="action" value="archive_checklist"><input type="hidden" name="id" value="'.$id.'"><button class="btn ghost">آرشیو</button></form><form method="post" onsubmit="return confirm(\'چک‌لیست حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_checklist"><input type="hidden" name="id" value="'.$id.'"><button class="btn danger">حذف</button></form></div></div><div class="layout-2"><details class="panel collapsible-panel" data-collapse-key="checklist-items" open><summary class="collapse-summary"><div><h2>موارد چک‌لیست</h2><p class="muted">'.fa_digits($pct).'٪ انجام شده</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><div class="progress-bar large"><i style="width:'.$pct.'%"></i></div><div class="sortable-list" data-sort="checklist">';
    if(!$items)echo '<div class="empty small">هنوز موردی اضافه نشده.</div>';foreach($items as$i){$itemNo=(string)($i['_stage_number']??'1');$itemDepth=(int)($i['_stage_depth']??0);echo '<div class="task-row task-row-editable '.($i['is_done']?'done':'').'" draggable="true" data-id="'.$i['id'].'" data-parent-id="'.(int)($i['parent_item_id']??0).'" style="--check-depth:'.$itemDepth.'"><span class="checklist-tree-no">'.fa_digits($itemNo).'</span><span class="drag">⋮⋮</span><form method="post">'.csrf_field().'<input type="hidden" name="action" value="toggle_checklist_item"><input type="hidden" name="item_id" value="'.$i['id'].'"><button class="check-btn compact-check" aria-label="تغییر وضعیت انجام">'.($i['is_done']?'✓':'').'</button></form><div class="editable-item-main"><div class="editable-item-title-row"><strong class="task-display-content">'.e($i['content']).'</strong><button type="button" class="btn mini copy-direct" data-copy-value="'.e($i['content']).'">⧉ کپی</button></div><div class="item-dates"><span>ثبت '.e(fa_digits(fa_date($i['created_at']))).'</span><span>انجام '.e($i['completed_at']?fa_digits(fa_date($i['completed_at'])):'—').'</span>'.($i['reminder_at']?'<span>یادآوری '.e(reminder_display($i['reminder_at'])).'</span>':'').'</div>'.(!empty($i['description'])?'<p class="stage-display-description">'.nl2br(e($i['description'])).'</p>':'').(!empty($i['link_url'])?'<a class="inline-resource-link" href="'.e($i['link_url']).'" target="_blank">↗ '.e($i['link_url']).'</a>':'').render_entity_media_manager($db,$uid,'checklist_item',(int)$i['id']).'<details class="inline-editor-details checklist-child-add"><summary>＋ افزودن زیرشاخه</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="add_checklist_item"><input type="hidden" name="checklist_id" value="'.$id.'"><input type="hidden" name="parent_item_id" value="'.(int)$i['id'].'"><label>متن زیرشاخه<input name="content" required></label><label>توضیح<textarea name="description" rows="2"></textarea></label><label>پیوند<input type="url" name="link_url"></label><button class="btn mini primary">افزودن زیرشاخه</button></form></details><details class="inline-editor-details"><summary>✎ ویرایش</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="edit_checklist_item"><input type="hidden" name="item_id" value="'.$i['id'].'"><label>متن<input name="content" value="'.e($i['content']).'" required></label><label>توضیح<textarea name="description" rows="2">'.e($i['description']??'').'</textarea></label><label>پیوند<input type="url" name="link_url" value="'.e($i['link_url']??'').'"></label><div class="reminder-fields"><label>یادآوری<input name="reminder_date" data-jalali-date value="'.e(jalali_date_only($i['reminder_at']??'')).'"></label><label>ساعت<input name="reminder_time" type="time" value="'.e(!empty($i['reminder_at'])?date('H:i',strtotime($i['reminder_at'])):'').'"></label></div><button class="btn mini primary">ذخیره تغییرات</button></form></details></div><form method="post" onsubmit="return confirm(\'حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_checklist_item"><input type="hidden" name="item_id" value="'.$i['id'].'"><button class="icon-btn danger-text">×</button></form></div>';}
    echo '</div><form method="post" class="quick-add quick-add-link">'.csrf_field().'<input type="hidden" name="action" value="add_checklist_item"><input type="hidden" name="checklist_id" value="'.$id.'"><input type="hidden" name="parent_item_id" value="0"><input name="content" placeholder="مورد جدید…" required><input name="description" placeholder="توضیح اختیاری"><input name="link_url" placeholder="پیوند اختیاری"><button class="btn primary">افزودن</button></form>'.render_entity_media_manager($db,$uid,'checklist',$id,'رسانه و فایل‌های چک‌لیست').'</div></details><aside class="side-stack"><details class="panel collapsible-panel" data-collapse-key="checklist-settings" open><summary class="collapse-summary"><div><h3>مشخصات چک‌لیست</h3><p class="muted">مستقل یا مرتبط با پروژه</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="save_checklist"><input type="hidden" name="id" value="'.$id.'"><label>عنوان<input name="title" value="'.e($c['title']).'"></label><label>موضوع<input name="subject" value="'.e($c['subject']??'').'"></label><label>پروژه مرتبط<select name="project_id"><option value="0">مستقل</option>';foreach($projects as$p)echo '<option value="'.$p['id'].'" '.((int)$c['project_id']===(int)$p['id']?'selected':'').'>'.e($p['title']).'</option>';echo '</select></label><label>توضیح<textarea name="description" rows="5">'.e($c['description']).'</textarea></label><div class="reminder-fields"><label>یادآوری در تاریخ<input name="reminder_date" data-jalali-date value="'.e(jalali_date_only($c['reminder_at']??'')).'"></label><label>ساعت<input name="reminder_time" type="time" value="'.e(!empty($c['reminder_at'])?date('H:i',strtotime($c['reminder_at'])):'').'"></label></div><button class="btn ghost">ذخیره تغییرات</button></form></div></details>';render_share_panel($db,$uid,'checklist',$id,'این چک‌لیست');render_public_listing_panel($db,$uid,'checklist',$id,'این چک‌لیست');echo '</aside></div>';
}
function render_projects(PDO $db,int $uid): void {
    $cat=isset($_GET['cat']) ? normalize_content_category((string)$_GET['cat']) : '';
    $sql='SELECT * FROM projects WHERE user_id=? AND is_archived=0';$params=[$uid];
    if($cat!==''){$sql.=' AND category=?';$params[]=$cat;}
    $sql.=' ORDER BY CASE status WHEN "active" THEN 0 WHEN "planning" THEN 1 WHEN "maintenance" THEN 2 WHEN "paused" THEN 3 WHEN "done" THEN 4 ELSE 5 END,updated_at DESC';
    $q=$db->prepare($sql);$q->execute($params);$rows=$q->fetchAll();
    $cq=$db->prepare('SELECT category,COUNT(*) total FROM projects WHERE user_id=? AND is_archived=0 GROUP BY category ORDER BY total DESC,category');$cq->execute([$uid]);$cats=$cq->fetchAll();
    echo '<div class="page-head compact"><div><p class="eyebrow">Projects</p><h1>پروژه‌ها</h1><p class="muted">پروژه‌ها را بر اساس حوزه یا کاربرد دسته‌بندی کن.</p></div><a class="btn primary" href="'.url('project').'">＋ پروژه جدید</a></div>';
    render_public_section_panel($db,$uid,'project');
    if($cats){echo '<div class="category-filter"><a class="'.($cat===''?'active':'').'" href="'.url('projects').'">همه</a>';foreach($cats as$c)echo '<a class="'.($cat===$c['category']?'active':'').'" href="'.url('projects',['cat'=>$c['category']]).'">'.e($c['category']).' <small>'.(int)$c['total'].'</small></a>';echo '</div>';}
    echo '<div class="project-grid">';
    if(!$rows) echo '<div class="empty wide">پروژه‌ای در این دسته وجود ندارد.</div>';
    foreach($rows as $p){[$d,$t,$pct]=project_progress($db,$p['id']);$status=['planning'=>'در برنامه‌ریزی','active'=>'در حال انجام','paused'=>'متوقف','maintenance'=>'نگهداری / پشتیبانی','done'=>'تکمیل'][$p['status']]??$p['status'];echo '<a class="project-card" href="'.url('project',['id'=>$p['id']]).'"><div class="project-card-top"><span class="project-type"><i>'.e(project_type_icon($p['project_type']??'other')).'</i>'.e(project_type_label($p['project_type']??'other')).'</span><span class="badge">'.e($p['category']?:'عمومی').'</span><b>'.$pct.'٪</b></div><h3>'.e($p['title']).'</h3><p>'.e($p['description'] ?: 'بدون توضیح').'</p><div class="project-meta-line"><span class="badge status-'.$p['status'].'">'.$status.'</span>'.(!empty($p['project_url'])?'<span class="mini-url">↗ '.e(parse_url($p['project_url'],PHP_URL_HOST)?:$p['project_url']).'</span>':'').'</div><div class="progress-bar"><i style="width:'.$pct.'%"></i></div><footer><span>'.$d.' / '.$t.' مرحله</span><span>'.e(fa_date($p['updated_at'])).'</span></footer></a>';}
    echo '</div>';
}
function render_project(PDO $db,int $uid,int $id,array $config): void {
    $p=$id?owned_row($db,'projects',$id,$uid):null;
    $types=project_types();
    if(!$id){
        echo '<div class="page-head compact"><div><a class="back" href="'.url('projects').'">→ پروژه‌ها</a><h1>پروژه جدید</h1><p class="muted">اطلاعات پایه را ثبت کن؛ همه موارد بعداً قابل ویرایش‌اند.</p></div></div><form method="post" class="panel project-details-form">'.csrf_field().'<input type="hidden" name="action" value="save_project"><div class="project-form-grid"><label class="span-2">عنوان پروژه<input name="title" required autofocus placeholder="نام پروژه"></label><label>دسته‌بندی<input list="project-category-list" name="category" value="عمومی" placeholder="عمومی"></label><datalist id="project-category-list">'.implode('',array_map(fn($c)=>'<option value="'.e($c).'"></option>',project_default_categories())).'</datalist><label>نوع پروژه<select name="project_type">';
        foreach($types as $key=>$meta) echo '<option value="'.e($key).'">'.e($meta[1].' '.$meta[0]).'</option>';
        echo '</select></label><label>وضعیت<select name="status"><option value="planning">در برنامه‌ریزی</option><option value="active" selected>در حال انجام</option><option value="paused">متوقف</option><option value="maintenance">نگهداری / پشتیبانی</option><option value="done">تکمیل</option></select></label><label>اولویت<select name="priority"><option value="low">کم</option><option value="normal" selected>عادی</option><option value="high">زیاد</option><option value="urgent">فوری</option></select></label><label>نسخه فعلی<input name="current_version" placeholder="مثلاً 1.2.5"></label><label>آدرس اصلی پروژه<input name="project_url" type="url" placeholder="https://example.com"></label><label>پنل مدیریت / داشبورد<input name="admin_url" type="url" placeholder="https://example.com/admin"></label><label>مخزن کد / Repository<input name="repository_url" type="url" placeholder="https://github.com/..."></label><label>تکنولوژی / Stack<input name="tech_stack" placeholder="PHP, WordPress, Flutter, ..."></label><label>مشتری / مالک<input name="client_name" placeholder="اختیاری"></label><label>تاریخ شروع <small class="muted">شمسی</small><input name="start_date" data-jalali-date inputmode="numeric" placeholder="1405/05/19"></label><label>مهلت / تاریخ هدف <small class="muted">شمسی</small><input name="due_date" data-jalali-date inputmode="numeric" placeholder="1405/06/31"></label><div class="reminder-fields span-2"><label>یادآوری در تاریخ<input name="reminder_date" data-jalali-date inputmode="numeric" placeholder="1405/05/20"></label><label>ساعت<input name="reminder_time" type="time"></label></div><label class="span-2">آدرس اختصاصی عمومی <small class="muted">مثلاً sample-project</small><div class="slug-input-row"><span>'.e(app_base_url()).'/</span><input name="public_slug" value="" placeholder="sample-project" dir="ltr"></div><small class="muted">ذخیره این آدرس پروژه را عمومی نمی‌کند؛ برای فعال‌شدن صفحه، انتشار عمومی را روشن کن.</small></label><label class="span-2">برچسب‌ها<input name="tags" placeholder="مثلاً wordpress, php, personal"></label><label class="span-all">توضیح پروژه<textarea name="description" rows="5" placeholder="هدف، محدوده و توضیحات کلی پروژه"></textarea></label></div><div class="project-form-actions"><button class="btn primary">ساخت پروژه</button><a class="btn ghost" href="'.url('projects').'">انصراف</a></div></form>';return;
    }
    if(!$p){echo '<div class="empty">پروژه پیدا نشد.</div>';return;}
    $rc=$db->prepare('SELECT id FROM project_stages WHERE project_id=? ORDER BY id DESC');$rc->execute([$id]);foreach($rc as$rr)recalc_project_stage_completion($db,(int)$rr['id'],false);
    [$d,$t,$pct]=project_progress($db,$id);
    $q=$db->prepare('SELECT * FROM project_stages WHERE project_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$q->execute([$id]);$stages=project_stage_tree_rows($q->fetchAll());$notesQ=$db->prepare('SELECT id,title FROM notes WHERE user_id=? AND is_archived=0 ORDER BY updated_at DESC,title');$notesQ->execute([$uid]);$availableStageNotes=$notesQ->fetchAll();
    $fq=$db->prepare('SELECT * FROM project_files WHERE project_id=? ORDER BY created_at DESC,id DESC');$fq->execute([$id]);$files=$fq->fetchAll();
    $suppQ=$db->prepare('SELECT sn.*,ps.title stage_title FROM project_supplemental_notes sn LEFT JOIN project_stages ps ON ps.id=sn.stage_id WHERE sn.project_id=? ORDER BY sn.position,sn.id');$suppQ->execute([$id]);$supplements=$suppQ->fetchAll();
    $comQ=$db->prepare('SELECT c.*,ps.title stage_title FROM project_stage_comments c JOIN project_stages ps ON ps.id=c.stage_id WHERE c.project_id=? AND c.user_id=? ORDER BY CASE c.status WHEN "pending" THEN 0 ELSE 1 END,c.id DESC');$comQ->execute([$id,$uid]);$stageComments=$comQ->fetchAll();
    $projectListing=public_listing_row($db,$uid,'project',$id);$liveMapQ=$db->prepare('SELECT stage_id FROM project_stage_template_links WHERE project_id=?');$liveMapQ->execute([$id]);foreach($liveMapQ as $lm)ensure_project_stage_template_sync($db,(int)$lm['stage_id']);$tplQ=$db->prepare('SELECT * FROM workflow_templates WHERE user_id=? ORDER BY CASE WHEN project_id=? THEN 0 WHEN project_id IS NULL OR project_id=0 THEN 1 ELSE 2 END,updated_at DESC');$tplQ->execute([$uid,$id]);$projectTemplates=$tplQ->fetchAll();$templatePreviewStagesByTemplate=[];$tpIds=array_map(fn($x)=>(int)$x['id'],$projectTemplates);if($tpIds){$ph=implode(',',array_fill(0,count($tpIds),'?'));$pvQ=$db->prepare("SELECT template_id,id,parent_stage_id,title,description,link_url,is_done,completed_at,position FROM workflow_template_stages WHERE template_id IN ($ph) ORDER BY template_id,position,id");$pvQ->execute($tpIds);foreach($pvQ as$pvRow)$templatePreviewStagesByTemplate[(int)$pvRow['template_id']][]=$pvRow;}$stiQ=$db->prepare("SELECT psi.id,psi.project_id,psi.stage_id,psi.template_id,psi.template_stage_id,psi.sync_enabled, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.title ELSE psi.title END AS title, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.description ELSE psi.description END AS description, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.link_url ELSE psi.link_url END AS link_url, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.position ELSE psi.position END AS position, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.is_done ELSE psi.is_done END AS is_done, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.completed_at ELSE psi.completed_at END AS completed_at, CASE WHEN psi.sync_enabled=1 AND wts.id IS NOT NULL THEN wts.parent_stage_id ELSE psi.parent_template_stage_id END AS parent_template_stage_id, psi.created_at,psi.updated_at FROM project_stage_template_items psi LEFT JOIN workflow_template_stages wts ON wts.id=psi.template_stage_id WHERE psi.project_id=? ORDER BY psi.stage_id,position,psi.id");$stiQ->execute([$id]);$templateItemsByStage=[];foreach($stiQ as$ti)$templateItemsByStage[(int)$ti['stage_id']][]=$ti;
    $liveClQ=$db->prepare('SELECT stage_id FROM project_stage_checklist_links WHERE project_id=?');$liveClQ->execute([$id]);foreach($liveClQ as$lr)ensure_project_stage_checklist_sync($db,(int)$lr['stage_id']);$stageClQ=$db->prepare('SELECT * FROM checklists WHERE user_id=? AND is_archived=0 ORDER BY CASE WHEN project_id=? THEN 0 WHEN project_id IS NULL OR project_id=0 THEN 1 ELSE 2 END,updated_at DESC');$stageClQ->execute([$uid,$id]);$stageChecklists=$stageClQ->fetchAll();$checklistPreviewItems=[];$scIds=array_map(fn($x)=>(int)$x['id'],$stageChecklists);if($scIds){$ph=implode(',',array_fill(0,count($scIds),'?'));$ciQ=$db->prepare("SELECT checklist_id,id,content,description,link_url,is_done,completed_at FROM checklist_items WHERE checklist_id IN ($ph) ORDER BY checklist_id,position,id");$ciQ->execute($scIds);foreach($ciQ as$ci)$checklistPreviewItems[(int)$ci['checklist_id']][]=$ci;}$sciQ=$db->prepare("SELECT pci.*,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.content ELSE pci.title END title,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.description ELSE pci.description END description,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.link_url ELSE pci.link_url END link_url,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.position ELSE pci.position END position,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.is_done ELSE pci.is_done END is_done,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.completed_at ELSE pci.completed_at END completed_at,CASE WHEN pci.sync_enabled=1 AND ci.id IS NOT NULL THEN ci.parent_item_id ELSE pci.parent_checklist_item_id END parent_checklist_item_id FROM project_stage_checklist_items pci LEFT JOIN checklist_items ci ON ci.id=pci.checklist_item_id WHERE pci.project_id=? ORDER BY pci.stage_id,position,pci.id");$sciQ->execute([$id]);$checklistItemsByStage=[];foreach($sciQ as$ci)$checklistItemsByStage[(int)$ci['stage_id']][]=$ci;
    $statusLabels=['planning'=>'در برنامه‌ریزی','active'=>'در حال انجام','paused'=>'متوقف','maintenance'=>'نگهداری / پشتیبانی','done'=>'تکمیل'];
    $priorityLabels=['low'=>'کم','normal'=>'عادی','high'=>'زیاد','urgent'=>'فوری'];
    $status=$statusLabels[$p['status']]??$p['status'];
    $priority=$priorityLabels[$p['priority']??'normal']??'عادی';

    echo '<div class="page-head"><div><a class="back" href="'.url('projects').'">→ پروژه‌ها</a><div class="title-with-type"><span class="project-type-icon">'.e(project_type_icon($p['project_type']??'other')).'</span><div><h1>'.e($p['title']).'</h1><p class="muted">'.e(project_type_label($p['project_type']??'other')).' · '.fa_digits($pct).'٪ پیشرفت — '.fa_digits($d).' از '.fa_digits($t).' مرحله'.(!empty($p['current_version'])?' · نسخه '.e($p['current_version']):'').($p['reminder_at']?' · یادآوری '.e(reminder_display($p['reminder_at'])):'').'</p></div></div></div><div class="head-actions">';
    if(!empty($p['project_url'])) echo '<a class="btn ghost" href="'.e($p['project_url']).'" target="_blank" rel="noopener noreferrer">↗ پروژه</a>';
    if(!empty($p['admin_url'])) echo '<a class="btn ghost" href="'.e($p['admin_url']).'" target="_blank" rel="noopener noreferrer">⌘ مدیریت</a>';
    if(!empty($p['repository_url'])) echo '<a class="btn ghost" href="'.e($p['repository_url']).'" target="_blank" rel="noopener noreferrer">⌘ مخزن</a>';
    echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="archive_project"><input type="hidden" name="id" value="'.$id.'"><button class="btn ghost">آرشیو</button></form><form method="post" onsubmit="return confirm(\'پروژه حذف شود؟ فایل‌های ZIP آن هم حذف می‌شوند.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_project"><input type="hidden" name="id" value="'.$id.'"><button class="btn danger">حذف</button></form></div></div>';

    echo '<div class="project-hero"><div><span class="eyebrow">PROJECT PROGRESS</span><strong>'.$pct.'٪</strong></div><div class="progress-bar large"><i style="width:'.$pct.'%"></i></div></div>';

    // Full editable project information. In v1.2.4 this section stopped after project type because $config was not passed into render_project().
    echo '<details class="panel project-info-panel collapsible-panel" data-collapse-key="project-info" open><summary class="collapse-summary project-info-head"><div><h2>مشخصات پروژه</h2><p class="muted">همه اطلاعات این بخش قابل ویرایش است.</p></div><div class="project-info-badges"><span class="badge status-'.e($p['status']).'">'.e($status).'</span><span class="badge priority-'.e($p['priority']??'normal').'">اولویت: '.e($priority).'</span><span class="collapse-chevron">⌄</span></div></summary><div class="collapse-content"><form method="post" class="project-details-form">'.csrf_field().'<input type="hidden" name="action" value="save_project"><input type="hidden" name="id" value="'.$id.'"><div class="project-form-grid"><label class="span-2">عنوان پروژه<input name="title" value="'.e($p['title']).'" required></label><label>دسته‌بندی<input list="project-category-list-edit" name="category" value="'.e($p['category']??'عمومی').'" placeholder="عمومی"></label><datalist id="project-category-list-edit">'.implode('',array_map(fn($c)=>'<option value="'.e($c).'"></option>',project_default_categories())).'</datalist><label>نوع پروژه<select name="project_type">';
    foreach($types as $key=>$meta) echo '<option value="'.e($key).'" '.(($p['project_type']??'other')===$key?'selected':'').'>'.e($meta[1].' '.$meta[0]).'</option>';
    echo '</select></label><label>وضعیت<select name="status">';
    foreach($statusLabels as $key=>$label) echo '<option value="'.e($key).'" '.(($p['status']??'active')===$key?'selected':'').'>'.e($label).'</option>';
    echo '</select></label><label>اولویت<select name="priority">';
    foreach($priorityLabels as $key=>$label) echo '<option value="'.e($key).'" '.(($p['priority']??'normal')===$key?'selected':'').'>'.e($label).'</option>';
    echo '</select></label><label>نسخه فعلی<input name="current_version" value="'.e($p['current_version']??'').'" placeholder="مثلاً 1.2.5"></label><label>آدرس اصلی پروژه<input name="project_url" type="url" value="'.e($p['project_url']??'').'" placeholder="https://example.com"></label><label>پنل مدیریت / داشبورد<input name="admin_url" type="url" value="'.e($p['admin_url']??'').'" placeholder="https://example.com/admin"></label><label>مخزن کد / Repository<input name="repository_url" type="url" value="'.e($p['repository_url']??'').'" placeholder="https://github.com/..."></label><label>تکنولوژی / Stack<input name="tech_stack" value="'.e($p['tech_stack']??'').'" placeholder="PHP, WordPress, Flutter, ..."></label><label>مشتری / مالک<input name="client_name" value="'.e($p['client_name']??'').'" placeholder="اختیاری"></label><label>تاریخ شروع <small class="muted">شمسی</small><input name="start_date" data-jalali-date inputmode="numeric" value="'.e(jalali_date_only($p['start_date']??'')).'" placeholder="1405/05/19"></label><label>مهلت / تاریخ هدف <small class="muted">شمسی</small><input name="due_date" data-jalali-date inputmode="numeric" value="'.e(jalali_date_only($p['due_date']??'')).'" placeholder="1405/06/31"></label><div class="reminder-fields span-2"><label>یادآوری در تاریخ<input name="reminder_date" data-jalali-date inputmode="numeric" value="'.e(jalali_date_only($p['reminder_at']??'')).'" placeholder="1405/05/20"></label><label>ساعت<input name="reminder_time" type="time" value="'.e(!empty($p['reminder_at'])?date('H:i',strtotime($p['reminder_at'])):'').'"></label></div><label class="span-2">آدرس اختصاصی عمومی <small class="muted">مثلاً sample-project</small><div class="slug-input-row"><span>'.e(app_base_url()).'/</span><input name="public_slug" value="'.e($projectListing['public_slug']??'').'" placeholder="sample-project" dir="ltr"></div><small class="muted">ذخیره این آدرس پروژه را عمومی نمی‌کند؛ برای فعال‌شدن صفحه، انتشار عمومی را روشن کن.</small></label><label class="span-2">برچسب‌ها<input name="tags" value="'.e($p['tags']??'').'" placeholder="مثلاً wordpress, php, personal"></label><label class="span-all">توضیح پروژه<textarea name="description" rows="5" placeholder="هدف، محدوده، توضیحات و نکات کلی">'.e($p['description']??'').'</textarea></label></div><div class="project-form-footer"><div class="project-meta-note"><span>ساخته‌شده: '.e(fa_date($p['created_at'])).'</span><span>آخرین ویرایش: '.e(fa_date($p['updated_at'])).'</span></div><button class="btn primary">ذخیره مشخصات پروژه</button></div></form></div></details>';

    echo '<div class="layout-2 project-work-layout"><details class="panel collapsible-panel" data-collapse-key="project-stages" open><summary class="collapse-summary"><div><h2>مراحل پروژه</h2><p class="muted">برای جابه‌جایی بکش و رها کن</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><div class="sortable-list stages" data-sort="project">';
    if(!$stages) echo '<div class="empty small">هنوز مرحله‌ای اضافه نشده.</div>';
    foreach($stages as $idx=>$st){$stageNumber=(string)($st['_stage_number']??($idx+1));$stageDepth=(int)($st['_stage_depth']??0);
        echo '<div class="stage-row stage-row-editable '.($st['is_done']?'done':'').'" draggable="true" data-id="'.$st['id'].'" data-parent-id="'.(int)($st['parent_stage_id']??0).'" style="--stage-depth:'.$stageDepth.'"><span class="drag">⋮⋮</span><span class="stage-no">'.fa_digits($stageNumber).'</span><form method="post">'.csrf_field().'<input type="hidden" name="action" value="toggle_project_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><button class="check-btn '.($stageDepth>0?'compact-check':'stage-circle-check').'">'.($st['is_done']?'✓':'').'</button></form><div class="editable-item-main"><div class="editable-item-title-row"><strong class="stage-display-title">'.e($st['title']).'</strong><div class="copy-pair"><button type="button" class="btn mini copy-direct" data-copy-value="'.e($st['title']).'">⧉ عنوان</button>'.($st['description']!==''?'<button type="button" class="btn mini copy-direct" data-copy-value="'.e($st['description']).'">⧉ توضیح</button>':'').'</div></div>';
        if($st['description']!=='') echo '<p class="stage-display-description">'.nl2br(e($st['description'])).'</p>';
        if(!empty($st['link_url'])) echo '<a class="inline-resource-link" href="'.e($st['link_url']).'" target="_blank" rel="noopener noreferrer">↗ '.e($st['link_url']).'</a>';
        echo render_entity_media_manager($db,$uid,'project_stage',(int)$st['id']);
        if(!empty($st['reminder_at'])) echo '<small class="reminder-inline">یادآوری: '.e(reminder_display($st['reminder_at'])).'</small>';
        if(!empty($st['completed_at'])) echo '<small class="completion-inline">انجام: '.e(fa_digits(fa_date($st['completed_at']))).'</small>';
        $stageSubitems=[];
        $tplSubs=$templateItemsByStage[(int)$st['id']]??[];
        if($tplSubs){$srcToItem=[];foreach($tplSubs as$rr)if(!empty($rr['template_stage_id']))$srcToItem[(int)$rr['template_stage_id']]=(int)$rr['id'];$treeInput=[];foreach($tplSubs as$rr){$rr['parent_stage_id']=!empty($rr['parent_template_stage_id'])?($srcToItem[(int)$rr['parent_template_stage_id']]??0):0;$treeInput[]=$rr;}foreach(project_stage_tree_rows($treeInput) as$rr)$stageSubitems[]=['kind'=>'template','row'=>$rr,'number'=>(string)$rr['_stage_number'],'depth'=>(int)$rr['_stage_depth']];}
        else {$clSubs=$checklistItemsByStage[(int)$st['id']]??[];if($clSubs){$srcToItem=[];foreach($clSubs as$rr)if(!empty($rr['checklist_item_id']))$srcToItem[(int)$rr['checklist_item_id']]=(int)$rr['id'];$treeInput=[];foreach($clSubs as$rr){$rr['parent_stage_id']=!empty($rr['parent_checklist_item_id'])?($srcToItem[(int)$rr['parent_checklist_item_id']]??0):0;$treeInput[]=$rr;}foreach(project_stage_tree_rows($treeInput) as$rr)$stageSubitems[]=['kind'=>'checklist','row'=>$rr,'number'=>(string)$rr['_stage_number'],'depth'=>(int)$rr['_stage_depth']];}}
        if($stageSubitems){echo '<div class="stage-template-subitems">';foreach($stageSubitems as$pack){$sub=$pack['row'];$kind=$pack['kind'];$subNo=$stageNumber.'-'.$pack['number'];$subDepth=(int)$pack['depth'];echo '<div class="stage-template-subitem '.(!empty($sub['is_done'])?'done':'').'" style="--sub-depth:'.$subDepth.'"><form method="post">'.csrf_field().'<input type="hidden" name="action" value="'.($kind==='template'?'toggle_project_template_item':'toggle_project_checklist_item').'"><input type="hidden" name="item_id" value="'.(int)$sub['id'].'"><button class="check-btn compact-check">'.(!empty($sub['is_done'])?'✓':'').'</button></form><div class="stage-subitem-body"><b>'.fa_digits($subNo).' · '.e($sub['title']).'</b>'.(!empty($sub['description'])?'<p>'.nl2br(e($sub['description'])).'</p>':'').(!empty($sub['link_url'])?'<a class="inline-resource-link" href="'.e($sub['link_url']).'" target="_blank" rel="noopener noreferrer">↗ '.e($sub['link_url']).'</a>':'').(($kind==='template')?render_media_cards_admin($db,(!empty($sub['sync_enabled'])&& !empty($sub['template_stage_id']))?'template_stage':'project_template_item',(!empty($sub['sync_enabled'])&& !empty($sub['template_stage_id']))?(int)$sub['template_stage_id']:(int)$sub['id']):render_media_cards_admin($db,(!empty($sub['sync_enabled'])&& !empty($sub['checklist_item_id']))?'checklist_item':'project_checklist_item',(!empty($sub['sync_enabled'])&& !empty($sub['checklist_item_id']))?(int)$sub['checklist_item_id']:(int)$sub['id'])).(!empty($sub['completed_at'])?'<small class="completion-inline">انجام: '.e(fa_digits(fa_date($sub['completed_at']))).'</small>':'').'<form method="post" class="subitem-sync-action">'.csrf_field().'<input type="hidden" name="action" value="'.($kind==='template'?(!empty($sub['sync_enabled'])?'detach_project_template_item':'reconnect_project_template_item'):(!empty($sub['sync_enabled'])?'detach_project_checklist_item':'reconnect_project_checklist_item')).'"><input type="hidden" name="item_id" value="'.(int)$sub['id'].'"><button class="btn mini ghost">'.(!empty($sub['sync_enabled'])?('همگام با '.($kind==='template'?'قالب':'چک‌لیست').' · قطع همگام‌سازی'):('مستقل · اتصال دوباره به '.($kind==='template'?'قالب':'چک‌لیست'))).'</button></form></div></div>';}echo '</div>'; }
        echo render_stage_linked_notes_manager($db,$uid,$id,(int)$st['id'],$availableStageNotes);
        echo '<details class="inline-editor-details child-stage-add-details"><summary>＋ افزودن زیرمرحله / شاخه</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="add_project_stage"><input type="hidden" name="project_id" value="'.$id.'"><input type="hidden" name="parent_stage_id" value="'.(int)$st['id'].'"><input type="hidden" name="stage_source" value="manual"><input type="hidden" name="source_id" value="0"><label>عنوان زیرمرحله<input name="title" required placeholder="مثلاً '.e($stageNumber).'-1"></label><label>توضیح<textarea name="description" rows="2"></textarea></label><label>پیوند<input type="url" name="link_url" placeholder="https://…"></label><label>وزن پیشرفت<input type="number" name="weight" value="1" min="0.1" max="100" step="0.1"></label><button class="btn mini primary">افزودن زیرمرحله</button></form></details>';
        echo '<details class="inline-editor-details"><summary>✎ ویرایش مرحله</summary><form method="post" class="inline-editor-form stage-editor-form">'.csrf_field().'<input type="hidden" name="action" value="edit_project_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><label>عنوان<input name="title" value="'.e($st['title']).'" required></label><label>توضیح<textarea name="description" rows="3" placeholder="توضیح مرحله">'.e($st['description']).'</textarea></label><label>پیوند<input type="url" name="link_url" value="'.e($st['link_url']??'').'" placeholder="https://…"></label><label>وزن پیشرفت<input type="number" name="weight" value="'.e((string)($st['weight']??1)).'" min="0.1" max="100" step="0.1"></label><div class="reminder-fields"><label>یادآوری<input name="reminder_date" data-jalali-date value="'.e(jalali_date_only($st['reminder_at']??'')).'"></label><label>ساعت<input name="reminder_time" type="time" value="'.e(!empty($st['reminder_at'])?date('H:i',strtotime($st['reminder_at'])):'').'"></label></div><button class="btn mini primary">ذخیره تغییرات</button></form></details><details class="inline-editor-details template-apply-details"><summary>⌘ قالب / زیرمرحله‌ها</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="apply_template_to_project_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><label>انتخاب قالب<select name="template_id" class="project-stage-template-select" data-template-preview-target="tpl-preview-'.$st['id'].'"><option value="0">انتخاب قالب…</option>';foreach($projectTemplates as$pt)echo '<option value="'.(int)$pt['id'].'">'.e($pt['title']).(((int)($pt['project_id']??0)===$id)?' — مرتبط با پروژه':'').'</option>';echo '</select></label><div id="tpl-preview-'.$st['id'].'" class="project-template-preview">';foreach($projectTemplates as$pt){$pvRows=$templatePreviewStagesByTemplate[(int)$pt['id']]??[];echo '<div class="template-preview-card" data-template-preview="'.(int)$pt['id'].'" hidden><header><b>'.e($pt['title']).'</b><small>'.fa_digits(count($pvRows)).' مورد</small></header>';if(!empty($pt['description']))echo '<p>'.nl2br(e($pt['description'])).'</p>';if(!$pvRows)echo '<div class="empty small">این قالب هنوز موردی ندارد.</div>';else{echo '<ol>';foreach($pvRows as$pvRow)echo '<li class="'.(!empty($pvRow['is_done'])?'done':'').'"><b>'.(!empty($pvRow['is_done'])?'✓ ':'').e($pvRow['title']).'</b>'.(!empty($pvRow['description'])?'<span>'.e($pvRow['description']).'</span>':'').(!empty($pvRow['link_url'])?'<small>↗ '.e($pvRow['link_url']).'</small>':'').(!empty($pvRow['completed_at'])?'<small>انجام: '.e(fa_digits(fa_date($pvRow['completed_at']))).'</small>':'').'</li>';echo '</ol>';}echo '</div>';}echo '</div><p class="muted mini-copy">مراحل قالب به‌صورت زیرمرحله‌های '.fa_digits($stageNumber.'-1'). '، '.fa_digits($stageNumber.'-2').' و … در همین مرحله اضافه می‌شوند.</p><button class="btn mini primary">اعمال قالب روی این مرحله</button></form><hr><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="apply_checklist_to_project_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><label>یا انتخاب چک‌لیست<select name="checklist_id" required><option value="">انتخاب چک‌لیست…</option>';foreach($stageChecklists as$cl)echo '<option value="'.(int)$cl['id'].'">'.e($cl['title']).(((int)($cl['project_id']??0)===$id)?' — مرتبط با پروژه':'').'</option>';echo '</select></label><p class="muted mini-copy">موارد چک‌لیست تا زمان قطع همگام‌سازی، عنوان، توضیح، پیوند، ترتیب، تیک و زمان انجام را زنده از چک‌لیست اصلی می‌گیرند.</p><button class="btn mini primary">اعمال چک‌لیست روی این مرحله</button></form></details></div><form method="post" onsubmit="return confirm(\'مرحله حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_project_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><button class="icon-btn danger-text">×</button></form></div>';
    }
    echo '</div><form method="post" class="quick-add vertical project-stage-add stage-source-form">'.csrf_field().'<input type="hidden" name="action" value="add_project_stage"><input type="hidden" name="project_id" value="'.$id.'"><input type="hidden" name="parent_stage_id" value="0"><div class="stage-source-grid"><label>روش افزودن مرحله<select name="stage_source" data-stage-source-select><option value="manual">مرحله دستی</option><option value="template">از قالب</option><option value="checklist">از چک‌لیست</option></select></label><label data-stage-source-box="template" hidden>قالب<select name="source_template_id" data-stage-source-id="template"><option value="">انتخاب قالب…</option>';foreach($projectTemplates as$pt)echo '<option value="'.(int)$pt['id'].'">'.e($pt['title']).(((int)($pt['project_id']??0)===$id)?' — مرتبط با پروژه':'').'</option>';echo '</select></label><label data-stage-source-box="checklist" hidden>چک‌لیست<select name="source_checklist_id" data-stage-source-id="checklist"><option value="">انتخاب چک‌لیست…</option>';foreach($stageChecklists as$cl)echo '<option value="'.(int)$cl['id'].'">'.e($cl['title']).(((int)($cl['project_id']??0)===$id)?' — مرتبط با پروژه':'').'</option>';echo '</select></label></div><input type="hidden" name="source_id" value="0" data-stage-source-value><input name="title" placeholder="عنوان مرحله جدید… (برای قالب/چک‌لیست اختیاری)"><input name="description" placeholder="توضیح اختیاری"><input name="link_url" placeholder="پیوند اختیاری https://…"><label>وزن پیشرفت<input type="number" name="weight" value="1" min="0.1" max="100" step="0.1"></label><p class="muted mini-copy">اگر قالب یا چک‌لیست انتخاب کنی، عنوان خالی از نام همان مورد پر می‌شود و زیرموارد همان لحظه ساخته می‌شوند.</p><button class="btn primary">افزودن مرحله</button></form></div></details>';
    echo '<details class="panel collapsible-panel project-comments-panel" data-collapse-key="project-comments"><summary class="collapse-summary"><div><h2>کامنت مراحل</h2><p class="muted">بازدیدکننده صفحه عمومی/اشتراکی می‌تواند برای هر مرحله نظر بفرستد؛ نظر بعد از تأیید تو نمایش داده می‌شود.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="save_project_comment_settings"><input type="hidden" name="project_id" value="'.$id.'"><label class="check-line"><input type="checkbox" name="allow_stage_comments" value="1" '.(!empty($p['allow_stage_comments'])?'checked':'').'> اجازه ارسال کامنت زیر مراحل پروژه</label><button class="btn mini primary">ذخیره</button></form><div class="stage-comment-admin-list">';
    if(!$stageComments)echo '<div class="empty small">هنوز کامنتی دریافت نشده.</div>';
    foreach($stageComments as$c){$sl=['pending'=>'در انتظار','approved'=>'تأییدشده','rejected'=>'ردشده'][$c['status']]??$c['status'];echo '<article class="stage-comment-admin"><header><div><span class="badge">'.e($c['stage_title']).'</span><b>'.e($c['sender_name']?:'ناشناس').'</b></div><small>'.e($sl).' · '.e(fa_date($c['created_at'])).'</small></header><p>'.nl2br(e($c['message'])).'</p><footer><form method="post">'.csrf_field().'<input type="hidden" name="action" value="stage_comment_status"><input type="hidden" name="comment_id" value="'.$c['id'].'"><select name="status"><option value="pending" '.($c['status']==='pending'?'selected':'').'>در انتظار</option><option value="approved" '.($c['status']==='approved'?'selected':'').'>تأیید</option><option value="rejected" '.($c['status']==='rejected'?'selected':'').'>رد</option></select><button class="btn mini ghost">ذخیره</button></form><form method="post" onsubmit="return confirm(\'کامنت حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_stage_comment"><input type="hidden" name="comment_id" value="'.$c['id'].'"><button class="btn mini danger">حذف</button></form></footer></article>';}
    echo '</div></div></details>';
    echo '<details class="panel collapsible-panel project-supplements-panel" data-collapse-key="project-supplements" open><summary class="collapse-summary"><div><h2>توضیحات تکمیلی</h2><p class="muted">به کل پروژه یا یک مرحله مشخص پیوست کن.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><div class="supplement-list">';
    if(!$supplements)echo '<div class="empty small">هنوز توضیح تکمیلی ثبت نشده.</div>';
    foreach($supplements as$sn){echo '<article class="supplement-card"><header><div><span class="badge">'.e($sn['stage_title']?'پیوست: '.$sn['stage_title']:'کل پروژه').'</span><h3>'.e($sn['title']).'</h3></div><div class="copy-pair"><button type="button" class="btn mini copy-direct" data-copy-value="'.e($sn['title']).'">⧉ عنوان</button>'.($sn['body']!==''?'<button type="button" class="btn mini copy-direct" data-copy-value="'.e($sn['body']).'">⧉ توضیح</button>':'').'</div></header>'.($sn['body']!==''?'<p>'.nl2br(e($sn['body'])).'</p>':'').(!empty($sn['link_url'])?'<a class="inline-resource-link" target="_blank" rel="noopener noreferrer" href="'.e($sn['link_url']).'">↗ '.e($sn['link_url']).'</a>':'').render_entity_media_manager($db,$uid,'project_supplement',(int)$sn['id'],'رسانه و ویس').'<footer><small>'.e(fa_date($sn['updated_at'])).($sn['show_public']?' · قابل نمایش در خروجی':' · خصوصی').'</small><details class="inline-editor-details"><summary>✎ ویرایش</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="edit_project_supplement"><input type="hidden" name="supplement_id" value="'.$sn['id'].'"><label>عنوان<input name="title" value="'.e($sn['title']).'" required></label><label>پیوست به مرحله<select name="stage_id"><option value="0">کل پروژه</option>';foreach($stages as$stOpt)echo '<option value="'.$stOpt['id'].'" '.((int)$sn['stage_id']===(int)$stOpt['id']?'selected':'').'>'.e($stOpt['title']).'</option>';echo '</select></label><label>توضیح<textarea name="body" rows="4">'.e($sn['body']).'</textarea></label><label>پیوند<input type="url" name="link_url" value="'.e($sn['link_url']).'"></label><label class="check-line"><input type="checkbox" name="show_public" value="1" '.($sn['show_public']?'checked':'').'> نمایش در خروجی عمومی/اشتراکی</label><button class="btn mini primary">ذخیره</button></form></details><form method="post" onsubmit="return confirm(\'توضیح تکمیلی حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_project_supplement"><input type="hidden" name="supplement_id" value="'.$sn['id'].'"><button class="btn mini danger">حذف</button></form></footer></article>';}
    echo '</div><form method="post" class="quick-add vertical supplement-add">'.csrf_field().'<input type="hidden" name="action" value="add_project_supplement"><input type="hidden" name="project_id" value="'.$id.'"><div class="field-grid"><label>عنوان<input name="title" placeholder="مثلاً توضیح تکمیلی شماره یک" required></label><label>پیوست به مرحله<select name="stage_id"><option value="0">کل پروژه</option>';foreach($stages as$stOpt)echo '<option value="'.$stOpt['id'].'">'.e($stOpt['title']).'</option>';echo '</select></label></div><label>توضیح<textarea name="body" rows="4" placeholder="جزئیات تکمیلی…"></textarea></label><label>پیوند اختیاری<input type="url" name="link_url" placeholder="https://…"></label><label class="check-line"><input type="checkbox" name="show_public" value="1"> نمایش در خروجی عمومی/اشتراکی</label><button class="btn primary">افزودن توضیح تکمیلی</button></form></div></details><aside class="side-stack">';

    // Linked checklists, workflow templates, and visitor feedback for this project.
    $clQ=$db->prepare('SELECT * FROM checklists WHERE user_id=? AND project_id=? AND is_archived=0 ORDER BY updated_at DESC');$clQ->execute([$uid,$id]);$linkedChecklists=$clQ->fetchAll();
    $tplQ=$db->prepare('SELECT wt.*,COUNT(wts.id) item_count,SUM(CASE WHEN wts.is_done=1 THEN 1 ELSE 0 END) done_count FROM workflow_templates wt LEFT JOIN workflow_template_stages wts ON wts.template_id=wt.id WHERE wt.user_id=? AND wt.project_id=? GROUP BY wt.id ORDER BY wt.updated_at DESC');$tplQ->execute([$uid,$id]);$linkedTemplates=$tplQ->fetchAll();
    $fbQ=$db->prepare("SELECT * FROM public_feedback WHERE user_id=? AND entity_type='project' AND entity_id=? ORDER BY CASE status WHEN 'new' THEN 0 ELSE 1 END,id DESC");$fbQ->execute([$uid,$id]);$projectFeedback=$fbQ->fetchAll();
    $allClQ=$db->prepare('SELECT id,title,subject,project_id FROM checklists WHERE user_id=? AND is_archived=0 ORDER BY CASE WHEN project_id=? THEN 0 ELSE 1 END,updated_at DESC');$allClQ->execute([$uid,$id]);$allChecklists=$allClQ->fetchAll();
    $allTplQ=$db->prepare('SELECT id,title,description,template_mode,project_id FROM workflow_templates WHERE user_id=? ORDER BY CASE WHEN project_id=? THEN 0 ELSE 1 END,updated_at DESC');$allTplQ->execute([$uid,$id]);$allTemplates=$allTplQ->fetchAll();
    echo '<details class="panel side-panel collapsible-panel" data-collapse-key="project-linked-work" open><summary class="collapse-summary"><div><h3>موارد مرتبط</h3><p class="muted">قالب‌ها و چک‌لیست‌های پروژه را همین‌جا انتخاب و مدیریت کن.</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><div class="relation-manager">';
    echo '<section class="relation-group"><div class="section-head"><div><b>چک‌لیست‌ها</b><small class="muted">انتخاب موجود یا ساخت مورد جدید</small></div><a class="btn mini ghost" href="'.url('checklist',['project_id'=>$id]).'">＋ جدید</a></div><form method="post" class="relation-link-form">'.csrf_field().'<input type="hidden" name="action" value="link_checklist_to_project"><input type="hidden" name="project_id" value="'.$id.'"><select name="checklist_id" required><option value="">انتخاب چک‌لیست موجود…</option>';foreach($allChecklists as$ac){if((int)($ac['project_id']??0)===$id)continue;echo '<option value="'.(int)$ac['id'].'">'.e($ac['title']).(!empty($ac['project_id'])?' — مرتبط با پروژه دیگر':'').'</option>';}echo '</select><button class="btn mini primary">اتصال</button></form><div class="related-mini-list">';
    if(!$linkedChecklists)echo '<div class="empty small">چک‌لیست مرتبطی نیست.</div>';foreach($linkedChecklists as$lc){[$ld,$lt,$lp]=checklist_progress($db,(int)$lc['id']);echo '<div class="related-manage-row"><a class="related-mini-row grow" href="'.url('checklist',['id'=>$lc['id']]).'"><div><b>'.e($lc['title']).'</b><small>'.fa_digits($lp).'٪ · '.e($lc['subject']??'').'</small></div><span>←</span></a><form method="post" onsubmit="return confirm(\'ارتباط این چک‌لیست با پروژه حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="unlink_checklist_from_project"><input type="hidden" name="project_id" value="'.$id.'"><input type="hidden" name="checklist_id" value="'.(int)$lc['id'].'"><button class="icon-btn danger-text" title="حذف ارتباط">×</button></form></div>';}
    echo '</div></section><section class="relation-group"><div class="section-head"><div><b>قالب‌ها</b><small class="muted">ارتباط با کل پروژه؛ استفاده داخل مرحله از بخش مراحل انجام می‌شود.</small></div><a class="btn mini ghost" href="'.url('template',['project_id'=>$id]).'">＋ جدید</a></div><form method="post" class="relation-link-form">'.csrf_field().'<input type="hidden" name="action" value="link_template_to_project"><input type="hidden" name="project_id" value="'.$id.'"><select name="template_id" required><option value="">انتخاب قالب موجود…</option>';foreach($allTemplates as$at){if((int)($at['project_id']??0)===$id)continue;echo '<option value="'.(int)$at['id'].'">'.e($at['title']).(!empty($at['project_id'])?' — مرتبط با پروژه دیگر':'').'</option>';}echo '</select><button class="btn mini primary">اتصال</button></form><div class="related-mini-list">';
    if(!$linkedTemplates)echo '<div class="empty small">قالب مرتبطی نیست.</div>';foreach($linkedTemplates as$ltp){$cnt=(int)$ltp['item_count'];$done=(int)$ltp['done_count'];$pp=$cnt?(int)round($done*100/$cnt):0;echo '<div class="related-manage-row"><a class="related-mini-row grow" href="'.url('template',['id'=>$ltp['id']]).'"><div><b>'.e($ltp['title']).'</b><small>'.(($ltp['template_mode']??'stages')==='checklist'?'چک‌لیستی · '.fa_digits($pp).'٪':'مرحله‌ای').' · '.fa_digits($cnt).' مورد</small></div><span>←</span></a><form method="post" onsubmit="return confirm(\'ارتباط این قالب با پروژه حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="unlink_template_from_project"><input type="hidden" name="project_id" value="'.$id.'"><input type="hidden" name="template_id" value="'.(int)$ltp['id'].'"><button class="icon-btn danger-text" title="حذف ارتباط">×</button></form></div>';}
    echo '</div></section></div></div></details>';
    echo '<details class="panel side-panel collapsible-panel" data-collapse-key="project-feedback"><summary class="collapse-summary"><div><h3>پیشنهادهای این پروژه</h3><p class="muted">بازخوردهای عمومی/اشتراکی مرتبط با همین پروژه</p></div><span class="badge">'.fa_digits(count($projectFeedback)).'</span></summary><div class="collapse-content"><div class="feedback-admin-list compact">';if(!$projectFeedback)echo '<div class="empty small">پیشنهادی برای این پروژه نیست.</div>';foreach($projectFeedback as$fr){$sl=['new'=>'جدید','reviewed'=>'بررسی‌شده','approved'=>'تأیید','rejected'=>'رد','applied'=>'اعمال‌شده'][$fr['status']]??$fr['status'];echo '<article class="feedback-admin-card mini"><header><b>'.e($fr['sender_name']?:'ناشناس').'</b><span class="feedback-status">'.e($sl).'</span></header><p>'.nl2br(e($fr['message'])).'</p><div class="feedback-actions"><button type="button" class="btn mini copy-direct" data-copy-value="'.e($fr['message']).'">⧉ کپی</button><form method="post">'.csrf_field().'<input type="hidden" name="action" value="feedback_status"><input type="hidden" name="feedback_id" value="'.$fr['id'].'"><select name="status"><option value="new">جدید</option><option value="reviewed">بررسی‌شده</option><option value="approved">تأیید</option><option value="rejected">رد</option><option value="applied">اعمال‌شده</option></select><button class="btn mini ghost">ذخیره</button></form></div></article>';}
    echo '</div></div></details>';
    $deps=professional_project_dependencies($db,$id);
    echo '<details class="panel side-panel collapsible-panel" data-collapse-key="project-dependencies"><summary class="collapse-summary"><div><h3>وابستگی مراحل</h3><p class="muted">مرحله وابسته تا تکمیل پیش‌نیاز، قابل تکمیل نیست.</p></div><span class="badge">'.fa_digits(count($deps)).'</span></summary><div class="collapse-content"><form method="post" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="add_stage_dependency"><label>مرحله<select name="stage_id" required><option value="">انتخاب مرحله…</option>';
    foreach($stages as$st)echo '<option value="'.(int)$st['id'].'">'.e(fa_digits($st['_stage_number']).' — '.$st['title']).'</option>';
    echo '</select></label><label>وابسته به<select name="depends_on_stage_id" required><option value="">انتخاب پیش‌نیاز…</option>';
    foreach($stages as$st)echo '<option value="'.(int)$st['id'].'">'.e(fa_digits($st['_stage_number']).' — '.$st['title']).'</option>';
    echo '</select></label><button class="btn mini primary">افزودن وابستگی</button></form><div class="related-mini-list">';
    if(!$deps)echo '<div class="empty small">وابستگی‌ای تعریف نشده.</div>';
    foreach($deps as$dep){echo '<div class="related-manage-row"><div class="grow"><b>'.e($dep['stage_title']).'</b><small>پس از: '.e($dep['depends_title']).' · '.(!empty($dep['depends_done'])?'✓ تکمیل':'در انتظار').'</small></div><form method="post">'.csrf_field().'<input type="hidden" name="action" value="delete_stage_dependency"><input type="hidden" name="stage_id" value="'.(int)$dep['stage_id'].'"><input type="hidden" name="depends_on_stage_id" value="'.(int)$dep['depends_on_stage_id'].'"><button class="icon-btn danger-text" title="حذف وابستگی">×</button></form></div>';}
    echo '</div></div></details>';
    $uploadStatus=project_upload_status($config);
    $uploadHint='آپلود قطعه‌ای فعال · سقف فایل پروژه: '.format_bytes((int)$uploadStatus['effective_bytes']).' · فایل‌ها خارج از public_html نگهداری می‌شوند.';
    if(!$uploadStatus['dir_writable']) $uploadHint.=' · هشدار: مسیر امن ذخیره‌سازی قابل نوشتن نیست.';
    echo '<details class="panel side-panel collapsible-panel" data-collapse-key="project-files" open><summary class="collapse-summary"><div><h3>فایل‌های پروژه</h3><p class="muted">اسناد، آرشیو، تصویر، صوت، ویدئو و فایل‌های پروژه</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><p class="muted mini-copy">فایل‌های مرتبط با پروژه اینجا نگهداری می‌شوند و هم‌زمان در «فایل‌های من» هم دیده می‌شوند. جدیدترین فایل بالای فهرست است.</p><div class="upload-status '.((!$uploadStatus['dir_writable'])?'bad':'').'">'.e($uploadHint).'</div><form method="post" enctype="multipart/form-data" class="stack upload-box">'.csrf_field().'<input type="hidden" name="action" value="upload_project_file"><input type="hidden" name="project_id" value="'.$id.'"><label>فایل<input type="file" name="project_file" required></label><small class="muted">آرشیو، سند، تصویر، صوت، ویدئو و فایل‌های متنی/کد متداول مجازند؛ فایل‌های اجرایی مسدودند.</small><div class="field-grid"><label>نسخه<input name="version_label" value="'.e($p['current_version']??'').'" placeholder="مثلاً v1.3.4"></label><label>یادداشت<input name="file_note" placeholder="اختیاری"></label></div><button class="btn primary" '.(!$uploadStatus['dir_writable']?'disabled':'').'>آپلود و ثبت</button></form><div class="project-files">';
    if(!$files) echo '<div class="empty small">هنوز فایلی ثبت نشده.</div>';
    foreach($files as $idx=>$f){$fx=(string)($f['file_ext']??pathinfo((string)$f['original_name'],PATHINFO_EXTENSION));echo '<div class="project-file"><div class="file-icon">'.e(managed_file_icon($fx)).'</div><div class="grow"><div class="file-title">'.e($f['original_name']).($idx===0?' <span class="badge latest">آخرین</span>':'').'</div><small>'.e($f['version_label']?:'بدون نسخه').' · '.e(format_bytes((int)$f['file_size'])).' · '.e(fa_date($f['created_at'])).'</small>'.(!empty($f['note'])?'<p>'.e($f['note']).'</p>':'').'</div><div class="file-actions"><a class="icon-btn" href="download.php?id='.$f['id'].'" title="دانلود">⇩</a><form method="post" onsubmit="return confirm(\'فایل حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_project_file"><input type="hidden" name="file_id" value="'.$f['id'].'"><button class="icon-btn danger-text" title="حذف">×</button></form></div></div>';}
    echo '</div></div></details>';
    render_share_panel($db,$uid,'project',$id,'این پروژه');
    render_public_listing_panel($db,$uid,'project',$id,'این پروژه');
    echo '</aside></div>';
}



function render_files(PDO $db,int $uid,array $config): void {
    $q=trim((string)($_GET['q']??''));$type=trim((string)($_GET['type']??''));$projectId=max(0,(int)($_GET['project_id']??0));$sort=(string)($_GET['sort']??'newest');
    $rows=[];
    $u=$db->prepare("SELECT uf.id,uf.original_name,uf.stored_name,uf.file_size,uf.file_ext,uf.mime_type,uf.note,uf.visibility,uf.share_token,uf.show_in_public_files,uf.created_at,uf.updated_at,'library' source,0 project_id,'فایل‌های من' project_title FROM user_files uf WHERE uf.user_id=?");$u->execute([$uid]);foreach($u as$r)$rows[]=$r;
    $pf=$db->prepare("SELECT pf.id,pf.original_name,pf.stored_name,pf.file_size,pf.file_ext,pf.mime_type,pf.note,pf.visibility,pf.share_token,pf.show_in_public_files,pf.created_at,pf.created_at updated_at,'project' source,p.id project_id,p.title project_title FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE p.user_id=?");$pf->execute([$uid]);foreach($pf as$r)$rows[]=$r;
    $rows=array_values(array_filter($rows,function($r)use($q,$type,$projectId){if($projectId&&(int)$r['project_id']!==$projectId)return false;$cat=file_category_from_ext((string)($r['file_ext']??''));if($type!==''&&$cat!==$type)return false;if($q!==''&&!str_contains(text_lower((string)$r['original_name'].' '.(string)$r['note'].' '.(string)$r['project_title']),text_lower($q)))return false;return true;}));
    usort($rows,function($a,$b)use($sort){return match($sort){'name'=>strnatcasecmp((string)$a['original_name'],(string)$b['original_name']),'size'=>(int)$b['file_size']<=>(int)$a['file_size'],default=>strcmp((string)$b['created_at'],(string)$a['created_at'])};});
    $pq=$db->prepare('SELECT id,title FROM projects WHERE user_id=? AND is_archived=0 ORDER BY title');$pq->execute([$uid]);$projects=$pq->fetchAll();$totalBytes=array_sum(array_map(fn($r)=>(int)$r['file_size'],$rows));$uploadStatus=project_upload_status($config);
    $manual=public_manual_files($config);
    echo '<div class="page-head compact"><div><p class="eyebrow">Files</p><h1>فایل‌های من</h1><p class="muted">فایل‌های مستقیم و همه فایل‌های پروژه‌ها در یک کتابخانه. انتشار هر فایل مستقل کنترل می‌شود.</p></div><div class="head-actions"><a class="btn ghost" target="_blank" href="'.e(app_base_url()).'/files">↗ صفحه عمومی فایل‌ها</a></div></div>';
    echo '<div class="files-toolbar panel"><form method="get" class="files-filter-form"><input type="hidden" name="page" value="files"><input name="q" value="'.e($q).'" placeholder="جست‌وجوی نام فایل، توضیح یا پروژه…"><select name="type"><option value="">همه نوع‌ها</option>';foreach(['archive'=>'آرشیو','document'=>'سند','image'=>'تصویر','audio'=>'صوت','video'=>'ویدئو','code'=>'کد/متن','other'=>'سایر'] as$k=>$v)echo '<option value="'.$k.'" '.($type===$k?'selected':'').'>'.$v.'</option>';echo '</select><select name="project_id"><option value="0">همه پروژه‌ها</option>';foreach($projects as$pr)echo '<option value="'.$pr['id'].'" '.($projectId===(int)$pr['id']?'selected':'').'>'.e($pr['title']).'</option>';echo '</select><select name="sort"><option value="newest" '.($sort==='newest'?'selected':'').'>جدیدترین</option><option value="name" '.($sort==='name'?'selected':'').'>نام</option><option value="size" '.($sort==='size'?'selected':'').'>حجم</option></select><button class="btn ghost">اعمال</button></form></div>';
    echo '<div class="files-layout"><section><div class="files-summary"><span>'.fa_digits(count($rows)).' فایل</span><span>'.e(format_bytes($totalBytes)).'</span></div><div class="files-grid">';
    if(!$rows)echo '<div class="empty wide">فایلی با این فیلتر پیدا نشد.</div>';
    foreach($rows as$f){$src=$f['source']==='project'?'project':'library';$download='download.php?source='.$src.'&id='.(int)$f['id'];$vis=(string)($f['visibility']??'private');$token=(string)($f['share_token']??'');$publicUrl=$token!==''?app_base_url().'/file/'.rawurlencode($token):'';$visLabel=['private'=>'خصوصی','share'=>'اشتراک با لینک','public'=>'عمومی'][$vis]??$vis;
        echo '<article class="file-library-card"><div class="file-icon large">'.e(managed_file_icon((string)$f['file_ext'])).'</div><div class="grow"><h3>'.e($f['original_name']).'</h3><p>'.($f['source']==='project'?'پروژه: <a href="'.url('project',['id'=>(int)$f['project_id']]).'">'.e($f['project_title']).'</a>':'آپلود مستقیم').'</p><small>'.e(strtoupper((string)$f['file_ext'])).' · '.e(format_bytes((int)$f['file_size'])).' · '.e(fa_date($f['created_at'])).' · '.e($visLabel).'</small>'.(!empty($f['note'])?'<div class="file-note">'.e($f['note']).'</div>':'').($publicUrl!==''?'<div class="file-public-url"><code>'.e($publicUrl).'</code><button type="button" class="btn mini copy-direct" data-copy-value="'.e($publicUrl).'">⧉</button></div>':'').'</div><div class="file-actions"><a class="btn mini ghost" href="'.e($download).'">⇩ دانلود</a><details class="file-publish-mini"><summary class="btn mini ghost">انتشار</summary><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="file_visibility"><input type="hidden" name="source" value="'.e($src).'"><input type="hidden" name="file_id" value="'.(int)$f['id'].'"><label>وضعیت<select name="visibility"><option value="private" '.($vis==='private'?'selected':'').'>خصوصی</option><option value="share" '.($vis==='share'?'selected':'').'>اشتراک با لینک</option><option value="public" '.($vis==='public'?'selected':'').'>عمومی</option></select></label><label class="check-line"><input type="checkbox" name="show_in_public_files" value="1" '.(!empty($f['show_in_public_files'])?'checked':'').'> نمایش در /work/files</label><button class="btn mini primary">ذخیره</button></form></details>';
        if($f['source']==='library')echo '<form method="post" onsubmit="return confirm(\'فایل حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_library_file"><input type="hidden" name="file_id" value="'.(int)$f['id'].'"><button class="btn mini danger">حذف</button></form>';else echo '<a class="btn mini ghost" href="'.url('project',['id'=>(int)$f['project_id']]).'">پروژه</a>';echo '</div></article>';}
    echo '</div></section><aside><details class="panel collapsible-panel" open data-collapse-key="files-upload"><summary class="collapse-summary"><div><h3>آپلود فایل</h3><p class="muted">فایل مستقل؛ پیش‌فرض خصوصی/حساس</p></div><span class="collapse-chevron">⌄</span></summary><div class="collapse-content"><form method="post" enctype="multipart/form-data" class="stack upload-box">'.csrf_field().'<input type="hidden" name="action" value="upload_library_file"><label>فایل<input type="file" name="library_file" required></label><label>توضیح<input name="file_note" placeholder="اختیاری"></label><small class="muted">فایل‌های حساس از مسیر امن سرو می‌شوند؛ فایل‌های اجرایی مسدودند.</small><button class="btn primary" '.(!$uploadStatus['dir_writable']?'disabled':'').'>آپلود</button></form></div></details><section class="panel"><h3>پوشه files</h3><p class="muted mini-copy"><code>'.e(ensure_public_files_dir($config)).'</code></p><p class="muted mini-copy">'.fa_digits(count($manual)).' فایل مستقیم؛ این بخش همیشه عمومی است.</p></section></aside></div>';
    $mq=trim((string)($_GET['manual_q']??''));$mdevice=trim((string)($_GET['device']??''));$mformat=trim((string)($_GET['format']??''));$mtopic=trim((string)($_GET['topic']??''));$mrows=array_values(array_filter($manual,function($f)use($mq,$mdevice,$mformat,$mtopic){if($mq!==''&&!str_contains(text_lower(($f['relative']??'').' '.($f['topic']??'').' '.($f['device']??'')),text_lower($mq)))return false;if($mdevice!==''&&($f['device']??'')!==$mdevice)return false;if($mformat!==''&&($f['ext']??'')!==$mformat)return false;if($mtopic!==''&&($f['topic']??'')!==$mtopic)return false;return true;}));$devices=[];$formats=[];$topics=[];foreach($manual as$mf){$devices[$mf['device']]=1;$formats[$mf['ext']]=1;$topics[$mf['topic']]=1;}ksort($devices);ksort($formats);ksort($topics);
    echo '<section class="panel manual-files-admin"><div class="section-head"><div><h2>فایل‌های مستقیم پوشه files</h2><p class="muted">جست‌وجو و فیلتر براساس موضوع، دستگاه و فرمت؛ افزودن/حذف فایل از پوشه خودکار این فهرست را به‌روز می‌کند.</p></div><span class="badge">'.fa_digits(count($mrows)).'</span></div><form method="get" class="files-filter-form manual-files-filter"><input type="hidden" name="page" value="files"><input name="manual_q" value="'.e($mq).'" placeholder="جست‌وجوی فایل مستقیم…"><select name="topic"><option value="">همه موضوع‌ها</option>';foreach(array_keys($topics) as$v)echo '<option value="'.e($v).'" '.($mtopic===$v?'selected':'').'>'.e($v).'</option>';echo '</select><select name="device"><option value="">همه دستگاه‌ها</option>';foreach(array_keys($devices) as$v)echo '<option value="'.e($v).'" '.($mdevice===$v?'selected':'').'>'.e($v).'</option>';echo '</select><select name="format"><option value="">همه فرمت‌ها</option>';foreach(array_keys($formats) as$v)echo '<option value="'.e($v).'" '.($mformat===$v?'selected':'').'>'.e(strtoupper($v?:'بدون پسوند')).'</option>';echo '</select><button class="btn ghost">اعمال</button></form><div class="manual-files-groups">';$groups=[];foreach($mrows as$mf)$groups[$mf['device']][$mf['topic']][]=$mf;foreach($groups as$dev=>$topicRows){echo '<details class="manual-device-group" open><summary><b>'.e($dev).'</b><span>'.fa_digits(array_sum(array_map('count',$topicRows))).' فایل</span></summary>';foreach($topicRows as$topicName=>$files2){echo '<div class="manual-topic-group"><h3>'.e($topicName).'</h3><div class="manual-file-list">';foreach($files2 as$mf){$href=app_base_url().'/public-file.php?manual='.rawurlencode($mf['relative']);echo '<a class="manual-file-row" href="'.e($href).'"><span class="file-icon">'.e(managed_file_icon($mf['ext'])).'</span><div><b>'.e($mf['name']).'</b><small>'.e(strtoupper($mf['ext']?:'FILE')).' · '.e(format_bytes($mf['size'])).' · '.e($mf['relative']).'</small></div><span>⇩</span></a>';}echo '</div></div>';}echo '</details>';}if(!$mrows)echo '<div class="empty">فایلی با این فیلتر پیدا نشد.</div>';echo '</div></section>';
}

function render_links(PDO $db,int $uid): void {
    ensure_user_link_types($db,$uid);$types=link_types($db,$uid);
    $folder=trim($_GET['folder']??'');$type=trim($_GET['type']??'');$health=trim($_GET['health']??'');$search=trim($_GET['lq']??'');$sort=$_GET['sort']??'updated';
    $sortMap=[
        'updated'=>'is_favorite DESC,updated_at DESC,id DESC',
        'opened'=>'CASE WHEN last_opened_at IS NULL THEN 1 ELSE 0 END,last_opened_at DESC,is_favorite DESC',
        'clicks'=>'click_count DESC,last_opened_at DESC,updated_at DESC',
        'created'=>'created_at DESC,id DESC',
        'title'=>'title COLLATE NOCASE ASC',
        'type'=>'link_type ASC,title COLLATE NOCASE ASC',
        'checked'=>'CASE WHEN last_checked_at IS NULL THEN 1 ELSE 0 END,last_checked_at DESC',
        'unused'=>'click_count ASC,CASE WHEN last_opened_at IS NULL THEN 0 ELSE 1 END,last_opened_at ASC',
    ];
    if(!isset($sortMap[$sort]))$sort='updated';
    $where=['user_id=?'];$params=[$uid];
    if($folder!==''){$where[]='folder=?';$params[]=$folder;}
    if($type!=='' && isset($types[$type])){$where[]='link_type=?';$params[]=$type;}
    if($health!==''){$where[]='health_status=?';$params[]=$health;}
    if($search!==''){$like='%'.$search.'%';$where[]='(title LIKE ? OR url LIKE ? OR folder LIKE ? OR description LIKE ? OR EXISTS(SELECT 1 FROM link_tag_map lm JOIN link_tags lt ON lt.id=lm.tag_id WHERE lm.link_id=links.id AND lt.name LIKE ?))';array_push($params,$like,$like,$like,$like,$like);}
    $whereSql=implode(' AND ',$where);
    $count=$db->prepare('SELECT COUNT(*) FROM links WHERE '.$whereSql);$count->execute($params);$total=(int)$count->fetchColumn();
    $per=50;$pages=max(1,(int)ceil($total/$per));$pageno=max(1,min((int)($_GET['p']??1),$pages));$offset=($pageno-1)*$per;
    $q=$db->prepare('SELECT * FROM links WHERE '.$whereSql.' ORDER BY '.$sortMap[$sort].' LIMIT '.$per.' OFFSET '.$offset);$q->execute($params);$rows=$q->fetchAll();
    $fq=$db->prepare("SELECT folder,COUNT(*) total FROM links WHERE user_id=? GROUP BY folder ORDER BY CASE WHEN folder='' THEN 0 ELSE 1 END,folder COLLATE NOCASE");$fq->execute([$uid]);$folders=$fq->fetchAll();
    $stats=link_cleanup_stats($db,$uid);
    $report=$_SESSION['import_report']??null;unset($_SESSION['import_report']);

    echo '<div class="page-head compact"><div><p class="eyebrow">Bookmarks</p><h1>پیوندها</h1><p class="muted">نمای فهرست ساده؛ توضیح هر پیوند با نگه‌داشتن ماوس روی همان ردیف نمایش داده می‌شود.</p></div><div class="head-actions"><a class="btn ghost" href="'.url('link-cleanup').'">⌁ پاک‌سازی</a><a class="btn ghost" href="export-bookmarks.php">⇩ خروجی HTML</a><a class="btn primary" href="'.url('link').'">＋ پیوند جدید</a></div></div>';
    render_public_section_panel($db,$uid,'link');
    if($report){$typeParts=[];foreach(array_slice($report['types']??[],0,5,true) as $k=>$c)$typeParts[]=e(($types[$k][0]??$k)).': '.(int)$c;echo '<div class="import-report"><b>'.(($report['new']??0).' پیوند قابل ورود').'</b><span>کل: '.(int)($report['total']??0).' · تکراری: '.(int)($report['duplicates']??0).' · URL پاک‌شده: '.(int)($report['tracking_cleaned']??0).'</span>'.($typeParts?'<small>'.implode('، ',$typeParts).'</small>':'').'</div>';}
    echo '<div class="link-summary"><a href="'.url('links').'"><b>'.(int)$stats['total'].'</b><span>همه</span></a><a href="'.url('links',['sort'=>'clicks']).'"><b>↗</b><span>پربازدید</span></a><a href="'.url('links',['health'=>'redirected']).'"><b>'.(int)$stats['redirected'].'</b><span>Redirect</span></a><a href="'.url('links',['health'=>'dead']).'"><b>'.(int)$stats['dead'].'</b><span>غیرفعال</span></a></div>';

    echo '<form class="link-filter panel" method="get"><input type="hidden" name="page" value="links"><label>جست‌وجو<input name="lq" value="'.e($search).'" placeholder="عنوان، آدرس، پوشه یا برچسب"></label><label>نوع<select name="type"><option value="">همه نوع‌ها</option>';
    foreach($types as $key=>$meta)echo '<option value="'.e($key).'" '.($type===$key?'selected':'').'>'.e($meta[1].' '.$meta[0]).'</option>';
    echo '</select></label><label>پوشه<select name="folder"><option value="">همه پوشه‌ها</option>';
    foreach($folders as $f){$fn=(string)($f['folder']??'');if($fn==='')continue;echo '<option value="'.e($fn).'" '.($folder===$fn?'selected':'').'>'.e($fn).' ('.(int)$f['total'].')</option>';}
    echo '</select></label><label>وضعیت<select name="health"><option value="">همه وضعیت‌ها</option>';
    foreach(['unknown','active','redirected','restricted','limited','warning','broken','dead'] as $st){$m=link_health_meta($st);echo '<option value="'.$st.'" '.($health===$st?'selected':'').'>'.e($m[0]).'</option>';}
    echo '</select></label><label>مرتب‌سازی<select name="sort"><option value="updated" '.($sort==='updated'?'selected':'').'>آخرین ویرایش</option><option value="opened" '.($sort==='opened'?'selected':'').'>آخرین بازدید</option><option value="clicks" '.($sort==='clicks'?'selected':'').'>بیشترین کلیک</option><option value="created" '.($sort==='created'?'selected':'').'>جدیدترین</option><option value="title" '.($sort==='title'?'selected':'').'>الفبایی</option><option value="type" '.($sort==='type'?'selected':'').'>نوع</option><option value="checked" '.($sort==='checked'?'selected':'').'>آخرین بررسی</option><option value="unused" '.($sort==='unused'?'selected':'').'>کم‌استفاده‌ترین</option></select></label><button class="btn primary">اعمال</button></form>';

    echo '<div class="layout-2 links-layout"><section><div class="section-head"><h2>'.number_format($total).' پیوند</h2><span class="muted">صفحه '.$pageno.' از '.$pages.'</span></div><div class="links-table"><div class="links-table-head"><span>عنوان</span><span>آدرس مستقیم</span><span>نوع</span><span>پوشه</span></div>';
    if(!$rows)echo '<div class="empty wide">پیوندی با این فیلتر پیدا نشد.</div>';
    foreach($rows as $r){
        $meta=$types[$r['link_type']]??$types['other'];
        $path=trim((string)$r['folder']);
        $folderLabel=$path!==''?$path:trim((string)($r['source_folder']??''));
        if($folderLabel==='')$folderLabel='—';
        $directUrl=trim((string)$r['url']);
        $desc=trim((string)$r['description']);if($desc==='')$desc='برای این پیوند توضیحی ثبت نشده است.';
        echo '<article class="link-list-row" tabindex="0"><span class="link-title-cell"><a href="go.php?id='.$r['id'].'" target="_blank" rel="noopener noreferrer">'.e($r['title']).'</a>'.($r['is_favorite']?'<i title="علاقه‌مندی">★</i>':'').'</span><span class="link-url-cell" dir="ltr"><a href="'.e($directUrl).'" target="_blank" rel="noopener noreferrer" title="'.e($directUrl).'">'.e(text_substr($directUrl,0,95)).'</a></span><span class="link-type-cell"><b>'.e($meta[1]).'</b> '.e($meta[0]).'</span><span class="link-folder-cell">'.e(text_substr($folderLabel,0,85)).'</span><div class="link-hover-card"><strong>'.e($r['title']).'</strong><p>'.e($desc).'</p><div><a href="'.url('link',['id'=>$r['id']]).'">ویرایش / جزئیات</a><a href="'.e($directUrl).'" target="_blank" rel="noopener noreferrer">لینک مستقیم ↗</a><a href="go.php?id='.$r['id'].'" target="_blank" rel="noopener noreferrer">باز کردن با ثبت بازدید ↗</a></div></div></article>';
    }
    echo '</div>';
    if($pages>1){$base=$_GET;$base['page']='links';unset($base['p']);echo '<nav class="pagination">';if($pageno>1){$base['p']=$pageno-1;echo '<a class="btn ghost" href="index.php?'.e(http_build_query($base)).'">قبلی</a>';}echo '<span>'.$pageno.' / '.$pages.'</span>';if($pageno<$pages){$base['p']=$pageno+1;echo '<a class="btn ghost" href="index.php?'.e(http_build_query($base)).'">بعدی</a>';}echo '</nav>';}
    echo '</section><aside class="side-stack">';

    echo '<section class="panel side-panel"><h3>ورود از مرورگر</h3><p class="muted mini-copy">Firefox JSON یا فایل HTML استاندارد Chrome/Edge/Brave/Firefox را وارد کن. مسیر پوشه‌ها و تاریخ‌های Firefox حفظ می‌شوند.</p><form method="post" enctype="multipart/form-data" class="stack">'.csrf_field().'<input type="hidden" name="action" value="import_bookmarks"><label>فایل Bookmarks<input type="file" name="bookmarks_file" accept=".json,.html,.htm,application/json,text/html" required></label><label>پیشوند پوشه<input name="folder_prefix" placeholder="اختیاری؛ مثلاً Firefox"></label><label class="check-line"><input type="checkbox" name="preserve_folders" value="1" checked> حفظ پوشه‌های اصلی مرورگر</label><label class="check-line"><input type="checkbox" name="auto_classify" value="1" checked> تشخیص خودکار نوع و برچسب</label><label class="check-line"><input type="checkbox" name="clean_tracking" value="1" checked> حذف UTM / gclid / fbclid و Tracking</label><label>عملیات<select name="import_mode"><option value="analyze">فقط تحلیل، بدون ورود</option><option value="import">تحلیل و Import</option></select></label><button class="btn primary">پردازش فایل</button></form></section>';

    echo '<section class="panel side-panel"><h3>بررسی سلامت</h3><p class="muted mini-copy">در هر اجرا چند لینک بررسی می‌شود. خطای واقعی باید ۳ بار تکرار شود تا لینک «غیرفعال» شود.</p><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="check_links_health"><label>محدوده<select name="scope"><option value="unknown">بررسی‌نشده‌ها</option><option value="next">قدیمی‌ترین بررسی‌ها</option><option value="problems">مشکل‌دارها</option><option value="redirected">Redirectها</option></select></label><label>تعداد<select name="limit"><option>5</option><option selected>10</option><option>15</option><option>20</option><option>25</option></select></label><button class="btn ghost">بررسی الآن</button></form></section>';

    $custom=$db->prepare('SELECT * FROM link_type_definitions WHERE user_id=? ORDER BY label');$custom->execute([$uid]);$customRows=$custom->fetchAll();
    echo '<section class="panel side-panel"><h3>مدیریت نوع پیوند</h3><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="add_link_type"><input name="type_icon" value="◇" maxlength="3" title="آیکون"><input name="type_label" placeholder="نوع جدید" required><button class="btn mini primary">افزودن</button></form>';
    foreach($customRows as $ct)echo '<div class="taxonomy-manage-row"><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="save_link_type"><input type="hidden" name="type_id" value="'.(int)$ct['id'].'"><input name="type_icon" value="'.e($ct['icon']).'" maxlength="3"><input name="type_label" value="'.e($ct['label']).'"><button class="btn mini ghost">ذخیره</button></form><form method="post" onsubmit="return confirm(\'نوع حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_link_type"><input type="hidden" name="type_id" value="'.(int)$ct['id'].'"><button class="icon-btn danger-text">×</button></form></div>';
    if(!$customRows)echo '<p class="muted mini-copy">نوعی ثبت نشده است.</p>';echo '</section>'; $mFolders=link_folders($db,$uid); echo '<section class="panel side-panel"><h3>مدیریت پوشه / گروه</h3><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="save_link_folder"><input name="folder_name" placeholder="پوشه / گروه جدید" required><button class="btn mini primary">افزودن</button></form>';foreach($mFolders as$mf)echo '<div class="taxonomy-manage-row"><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="save_link_folder"><input type="hidden" name="folder_id" value="'.(int)$mf['id'].'"><input name="folder_name" value="'.e($mf['name']).'"><button class="btn mini ghost">ذخیره</button></form><form method="post" onsubmit="return confirm(\'پوشه حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_link_folder"><input type="hidden" name="folder_id" value="'.(int)$mf['id'].'"><button class="icon-btn danger-text">×</button></form></div>';echo '</section></aside></div>';
}

function render_link(PDO $db,int $uid,int $id): void {
    $r=$id?owned_row($db,'links',$id,$uid):null;if($id&&!$r){echo '<div class="empty">پیوند پیدا نشد.</div>';return;}
    ensure_user_link_types($db,$uid);$types=link_types($db,$uid);$managedFolders=link_folders($db,$uid);$tags=$r?get_link_tags($db,$id):[];
    echo '<div class="page-head compact"><div><a class="back" href="'.url('links').'">→ پیوندها</a><h1>'.($r?'ویرایش پیوند':'پیوند جدید').'</h1></div><div class="head-actions">';
    if($r){echo '<a class="btn primary" href="go.php?id='.$r['id'].'" target="_blank" rel="noopener noreferrer">↗ باز کردن</a><form method="post" onsubmit="return confirm(\'پیوند حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_link"><input type="hidden" name="id" value="'.$r['id'].'"><button class="btn danger">حذف</button></form>';}
    echo '</div></div><div class="layout-2 links-layout"><section><form method="post" class="panel form-panel smart-link-form">'.csrf_field().'<input type="hidden" name="action" value="save_link"><input type="hidden" name="id" value="'.($r['id']??0).'"><label>آدرس پیوند<div class="smart-url-row"><input name="url" type="url" required autofocus value="'.e($r['url']??'').'" placeholder="https://example.com"><button type="button" class="btn ghost" data-fetch-link-meta>✦ دریافت اطلاعات</button></div><small class="smart-meta-status muted" data-smart-meta-status>URL را وارد کن؛ عنوان، توضیح، نوع و پوشه فقط به‌صورت پیشنهاد پر می‌شوند.</small></label><label>عنوان<input name="title" required value="'.e($r['title']??'').'" placeholder="مثلاً GitHub پروژه"></label><div class="field-grid"><label>نوع<select name="link_type">';
    foreach($types as $key=>$meta)echo '<option value="'.e($key).'" '.(($r['link_type']??'website')===$key?'selected':'').'>'.e($meta[1].' '.$meta[0]).'</option>';
    echo '</select></label><label>پوشه / گروه<select name="folder"><option value="">بدون پوشه</option>';foreach($managedFolders as$mf)echo '<option value="'.e($mf['name']).'" '.(($r['folder']??'')===$mf['name']?'selected':'').'>'.e($mf['name']).'</option>';echo '</select></label></div><label>Favicon <small class="muted">اختیاری و قابل تغییر</small><input name="favicon_url" type="url" value="'.e($r['favicon_url']??'').'" placeholder="https://site.com/favicon.ico"></label><label>برچسب‌ها<input name="tags" value="'.e(implode('، ',$tags)).'" placeholder="مثلاً AI، Coding، Reference"></label><label>توضیح<textarea name="description" rows="5" placeholder="اختیاری">'.e($r['description']??'').'</textarea></label><label class="check-line"><input type="checkbox" name="clean_tracking" value="1" checked> حذف پارامترهای تبلیغاتی شناخته‌شده هنگام ذخیره</label><button class="btn primary">ذخیره پیوند</button></form></section>';
    if($r){$hm=link_health_meta((string)$r['health_status']);$checks=$db->prepare('SELECT * FROM link_health_checks WHERE link_id=? ORDER BY id DESC LIMIT 8');$checks->execute([$id]);$history=$checks->fetchAll();
        echo '<aside class="side-stack"><section class="panel side-panel"><h3>آمار استفاده</h3><div class="link-detail-stats"><div><b>'.(int)$r['click_count'].'</b><span>کلیک</span></div><div><b>'.e($hm[1]).'</b><span>'.e($hm[0]).'</span></div></div><div class="detail-list"><span>آخرین بازدید</span><b>'.e($r['last_opened_at']?fa_date($r['last_opened_at']):'—').'</b><span>آخرین ویرایش</span><b>'.e(fa_date($r['updated_at'])).'</b><span>آخرین بررسی</span><b>'.e($r['last_checked_at']?fa_date($r['last_checked_at']):'—').'</b><span>HTTP</span><b>'.((int)$r['http_status']?:'—').'</b><span>خطاهای متوالی</span><b>'.(int)$r['failure_count'].' / 3</b></div><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="check_single_link"><input type="hidden" name="id" value="'.$id.'"><button class="btn ghost">بررسی سلامت الآن</button></form>';
        if(!empty($r['final_url']))echo '<div class="redirect-box"><small>مقصد جدید</small><code>'.e($r['final_url']).'</code><form method="post">'.csrf_field().'<input type="hidden" name="action" value="update_link_from_redirect"><input type="hidden" name="id" value="'.$id.'"><button class="btn mini primary">جایگزینی با آدرس جدید</button></form></div>';
        echo '</section><section class="panel side-panel"><h3>منبع و Import</h3><div class="detail-list"><span>منبع</span><b>'.e($r['source']?:'manual').'</b><span>پوشه اصلی</span><b>'.e($r['source_folder']?:'—').'</b><span>تاریخ افزودن منبع</span><b>'.e($r['source_added_at']?fa_date($r['source_added_at']):'—').'</b><span>تاریخ ویرایش منبع</span><b>'.e($r['source_modified_at']?fa_date($r['source_modified_at']):'—').'</b></div></section>';
        echo '<section class="panel side-panel"><h3>تاریخچه سلامت</h3><div class="health-history">';if(!$history)echo '<div class="empty small">هنوز بررسی نشده.</div>';foreach($history as $h){$m=link_health_meta((string)$h['status']);echo '<div><span>'.e($m[1]).'</span><b>'.e($m[0]).'</b><small>'.((int)$h['http_status']?'HTTP '.(int)$h['http_status'].' · ':'').e(fa_date($h['checked_at'])).'</small></div>';}echo '</div></section></aside>';
    } else echo '<aside></aside>';
    echo '</div>';
    if($r) render_public_listing_panel($db,$uid,'link',$id,'این پیوند');
}

function render_link_cleanup(PDO $db,int $uid): void {
    $s=link_cleanup_stats($db,$uid);
    echo '<div class="page-head compact"><div><a class="back" href="'.url('links').'">→ پیوندها</a><p class="eyebrow">Library Health</p><h1>پاک‌سازی پیوندها</h1><p class="muted">Duplicate، Tracking URL، Redirect و لینک‌های واقعاً غیرفعال را مدیریت کن.</p></div></div>';
    echo '<div class="cleanup-grid"><div class="cleanup-stat"><b>'.(int)$s['total'].'</b><span>کل پیوندها</span></div><div class="cleanup-stat"><b>'.(int)$s['duplicates'].'</b><span>تکراری</span></div><div class="cleanup-stat"><b>'.(int)$s['http'].'</b><span>HTTP</span></div><div class="cleanup-stat"><b>'.(int)$s['https'].'</b><span>HTTPS</span></div><div class="cleanup-stat"><b>'.(int)$s['unknown'].'</b><span>بررسی‌نشده</span></div><div class="cleanup-stat"><b>'.(int)$s['problem'].'</b><span>مشکل‌دار</span></div><div class="cleanup-stat"><b>'.(int)$s['redirected'].'</b><span>Redirect</span></div><div class="cleanup-stat danger-stat"><b>'.(int)$s['dead'].'</b><span>غیرفعال قطعی</span></div></div>';
    echo '<div class="cleanup-actions"><section class="panel"><h2>۱. سازمان‌دهی و پاک‌سازی URL</h2><p class="muted">پارامترهای UTM/gclid/fbclid پاک می‌شوند، URL استاندارد می‌شود و پیوندهای عمومیِ بدون نوع تخصصی، بر اساس عنوان/دامنه/پوشه دسته‌بندی و برچسب‌گذاری می‌شوند.</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="organize_links"><button class="btn primary">سازمان‌دهی خودکار همه پیوندها</button></form></section>';
    echo '<section class="panel"><h2>۲. پیوندهای تکراری</h2><p class="muted">برای URL یکسان، Favorite، آمار کلیک، آخرین بازدید و برچسب‌ها در رکورد اصلی ادغام می‌شوند.</p><form method="post" onsubmit="return confirm(\'پیوندهای تکراری ادغام شوند؟\')">'.csrf_field().'<input type="hidden" name="action" value="merge_duplicate_links"><button class="btn ghost" '.($s['duplicates']?'':'disabled').'>ادغام '.(int)$s['duplicates'].' مورد تکراری</button></form></section>';
    echo '<section class="panel"><h2>۳. بررسی سلامت</h2><p class="muted">404/410، خطای سرور، DNS و Timeout ثبت می‌شود. 401/403 و 429 به‌عنوان لینک مرده حذف نمی‌شوند. هر خطای واقعی باید سه بار ثبت شود.</p><form method="post" class="compact-health-form">'.csrf_field().'<input type="hidden" name="action" value="check_links_health"><select name="scope"><option value="unknown">بررسی‌نشده‌ها</option><option value="next">قدیمی‌ترین بررسی‌ها</option><option value="problems">مشکل‌دارها</option></select><select name="limit"><option>5</option><option selected>10</option><option>20</option><option>25</option></select><button class="btn primary">شروع بررسی</button></form></section>';
    echo '<section class="panel danger-zone"><h2>۴. حذف غیرفعال‌ها</h2><p class="muted">فقط پیوندهایی حذف می‌شوند که دست‌کم سه بررسی ناموفق واقعی داشته و وضعیت «غیرفعال» گرفته‌اند.</p><a class="btn ghost" href="'.url('links',['health'=>'dead']).'">مشاهده قبل از حذف</a><form method="post" onsubmit="return confirm(\'همه پیوندهای غیرفعال قطعی حذف شوند؟ این عمل قابل بازگشت نیست.\')">'.csrf_field().'<input type="hidden" name="action" value="delete_dead_links"><button class="btn danger" '.($s['dead']?'':'disabled').'>حذف '.(int)$s['dead'].' پیوند غیرفعال</button></form></section></div>';
}

function render_templates(PDO $db,int $uid): void {
    $s=$db->prepare('SELECT wt.*,p.title project_title,COUNT(wts.id) stage_count,SUM(CASE WHEN wts.is_done=1 THEN 1 ELSE 0 END) done_count FROM workflow_templates wt LEFT JOIN projects p ON p.id=wt.project_id LEFT JOIN workflow_template_stages wts ON wts.template_id=wt.id WHERE wt.user_id=? GROUP BY wt.id ORDER BY wt.updated_at DESC');$s->execute([$uid]);$rows=$s->fetchAll();
    echo '<div class="page-head compact"><div><p class="eyebrow">Workflow</p><h1>مراحل / قالب‌ها</h1><p class="muted">قالب مستقل یا مرتبط با پروژه؛ در حالت چک‌لیستی انجام هر مورد را علامت بزن.</p></div><a class="btn primary" href="'.url('template').'">＋ قالب جدید</a></div><div class="card-grid">';if(!$rows)echo '<div class="empty wide">قالبی نداری.</div>';
    foreach($rows as$t){$count=(int)$t['stage_count'];$done=(int)$t['done_count'];$pct=$count?(int)round($done*100/$count):0;echo '<a class="template-card" href="'.url('template',['id'=>$t['id']]).'"><span class="template-icon">'.(($t['template_mode']??'stages')==='checklist'?'✓':'⌘').'</span><div><div class="card-kickers"><span class="badge">'.(($t['template_mode']??'stages')==='checklist'?'چک‌لیستی':'مرحله‌ای').'</span>'.($t['project_title']?'<span class="badge">'.e($t['project_title']).'</span>':'').'</div><h3>'.e($t['title']).'</h3><p>'.e($t['description']?:'بدون توضیح').'</p><small>'.fa_digits($count).' مورد'.(($t['template_mode']??'stages')==='checklist'?' · '.fa_digits($pct).'٪ انجام':'').'</small></div><span>←</span></a>';}
    echo '</div>';
}
function render_template(PDO $db,int $uid,int $id): void {
    $t=$id?owned_row($db,'workflow_templates',$id,$uid):null;$preProject=max(0,(int)($_GET['project_id']??0));$pq=$db->prepare('SELECT id,title FROM projects WHERE user_id=? AND is_archived=0 ORDER BY title');$pq->execute([$uid]);$projects=$pq->fetchAll();
    if(!$id){echo '<div class="page-head compact"><div><a class="back" href="'.url('templates').'">→ قالب‌ها</a><h1>قالب جدید</h1></div></div><form method="post" class="panel form-panel">'.csrf_field().'<input type="hidden" name="action" value="save_template"><label>نام قالب<input name="title" required autofocus></label><label>حالت<select name="template_mode"><option value="stages">مرحله‌ای</option><option value="checklist">چک‌لیستی</option></select></label><label>پروژه مرتبط<select name="project_id"><option value="0">مستقل</option>';foreach($projects as$p)echo '<option value="'.$p['id'].'" '.($preProject===(int)$p['id']?'selected':'').'>'.e($p['title']).'</option>';echo '</select></label><label>توضیح<textarea name="description" rows="4"></textarea></label><button class="btn primary">ساخت قالب</button></form>';return;}
    if(!$t){echo '<div class="empty">قالب پیدا نشد.</div>';return;}$s=$db->prepare('SELECT * FROM workflow_template_stages WHERE template_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$s->execute([$id]);$stages=project_stage_tree_rows($s->fetchAll());$mode=$t['template_mode']??'stages';$uf=$db->prepare('SELECT uf.* FROM user_files uf JOIN template_file_links tfl ON tfl.file_id=uf.id WHERE tfl.template_id=? ORDER BY uf.created_at DESC');$uf->execute([$id]);$templateFiles=$uf->fetchAll();$avail=$db->prepare('SELECT id,original_name,file_ext FROM user_files WHERE user_id=? ORDER BY created_at DESC LIMIT 200');$avail->execute([$uid]);$availableFiles=$avail->fetchAll();
    echo '<div class="page-head compact"><div><a class="back" href="'.url('templates').'">→ قالب‌ها</a><h1>'.e($t['title']).'</h1></div><form method="post" onsubmit="return confirm(\'قالب حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_template"><input type="hidden" name="id" value="'.$id.'"><button class="btn danger">حذف قالب</button></form></div><div class="layout-2"><section class="panel"><div class="section-head"><h2>'.($mode==='checklist'?'موارد چک‌لیست':'مراحل ثابت').'</h2><span class="muted">'.fa_digits(count($stages)).' مورد</span></div><div class="sortable-list" data-sort="template">';
    if(!$stages)echo '<div class="empty small">هنوز موردی اضافه نشده.</div>';foreach($stages as$idx=>$st){$tplNo=(string)($st['_stage_number']??($idx+1));$tplDepth=(int)($st['_stage_depth']??0);echo '<div class="template-stage template-stage-editable '.(!empty($st['is_done'])?'done':'').'" draggable="true" data-id="'.$st['id'].'" data-parent-id="'.(int)($st['parent_stage_id']??0).'" style="--template-depth:'.$tplDepth.'"><span class="drag">⋮⋮</span>';if($mode!=='checklist')echo '<b class="stage-no">'.fa_digits($tplNo).'</b>';echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="toggle_template_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><button class="check-btn compact-check" aria-label="تغییر وضعیت انجام">'.($st['is_done']?'✓':'').'</button></form>';echo '<div class="editable-item-main"><div class="editable-item-title-row"><strong class="stage-display-title">'.e($st['title']).'</strong><div class="copy-pair"><button type="button" class="btn mini copy-direct" data-copy-value="'.e($st['title']).'">⧉ عنوان</button>'.(!empty($st['description'])?'<button type="button" class="btn mini copy-direct" data-copy-value="'.e($st['description']).'">⧉ توضیح</button>':'').'</div></div>'.(!empty($st['description'])?'<p class="stage-display-description">'.nl2br(e($st['description'])).'</p>':'').(!empty($st['link_url'])?'<a class="inline-resource-link" href="'.e($st['link_url']).'" target="_blank" rel="noopener noreferrer">↗ '.e($st['link_url']).'</a>':'').($st['completed_at']?'<small class="completion-inline">انجام: '.e(fa_digits(fa_date($st['completed_at']))).'</small>':'').render_entity_media_manager($db,$uid,'template_stage',(int)$st['id']).'<details class="inline-editor-details"><summary>✎ ویرایش</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="edit_template_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><label>عنوان<input name="title" value="'.e($st['title']).'" required></label><label>توضیح<textarea name="description" rows="3">'.e($st['description']??'').'</textarea></label><label>پیوند<input type="url" name="link_url" value="'.e($st['link_url']??'').'"></label><button class="btn mini primary">ذخیره</button></form></details><details class="inline-editor-details template-child-add"><summary>＋ افزودن زیرشاخه</summary><form method="post" class="inline-editor-form">'.csrf_field().'<input type="hidden" name="action" value="add_template_stage"><input type="hidden" name="template_id" value="'.$id.'"><input type="hidden" name="parent_stage_id" value="'.(int)$st['id'].'"><label>عنوان زیرشاخه<input name="title" required></label><label>توضیح<textarea name="description" rows="2"></textarea></label><label>پیوند<input type="url" name="link_url"></label><button class="btn mini primary">افزودن</button></form></details></div><form method="post" onsubmit="return confirm(\'حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_template_stage"><input type="hidden" name="stage_id" value="'.$st['id'].'"><button class="icon-btn danger-text">×</button></form></div>';}
    echo '</div><form method="post" class="quick-add vertical template-stage-add">'.csrf_field().'<input type="hidden" name="action" value="add_template_stage"><input type="hidden" name="template_id" value="'.$id.'"><input name="title" placeholder="عنوان مورد جدید…" required><textarea name="description" rows="2" placeholder="توضیح اختیاری"></textarea><input type="url" name="link_url" placeholder="پیوند اختیاری"><button class="btn primary">افزودن</button></form></section><aside class="panel side-panel"><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="save_template"><input type="hidden" name="id" value="'.$id.'"><label>نام قالب<input name="title" value="'.e($t['title']).'"></label><label>حالت<select name="template_mode"><option value="stages" '.($mode==='stages'?'selected':'').'>مرحله‌ای</option><option value="checklist" '.($mode==='checklist'?'selected':'').'>چک‌لیستی</option></select></label><label>پروژه مرتبط<select name="project_id"><option value="0">مستقل</option>';foreach($projects as$p)echo '<option value="'.$p['id'].'" '.((int)$t['project_id']===(int)$p['id']?'selected':'').'>'.e($p['title']).'</option>';echo '</select></label><label>توضیح<textarea name="description" rows="4">'.e($t['description']).'</textarea></label><button class="btn ghost">ذخیره مشخصات</button></form><hr><p class="muted mini-copy">این قالب پروژه جدید نمی‌سازد. آن را از داخل مرحله پروژه انتخاب و اعمال کن.</p><hr><h3>فایل‌های قالب</h3><form method="post" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="attach_template_file"><input type="hidden" name="template_id" value="'.$id.'"><label>انتخاب از فایل‌های من<select name="file_id"><option value="0">انتخاب فایل…</option>';foreach($availableFiles as$af)echo '<option value="'.(int)$af['id'].'">'.e($af['original_name']).'</option>';echo '</select></label><button class="btn ghost">افزودن فایل</button></form><div class="template-file-list">';foreach($templateFiles as$tf)echo '<div class="template-file-row"><span>📎 '.e($tf['original_name']).'</span><form method="post">'.csrf_field().'<input type="hidden" name="action" value="detach_template_file"><input type="hidden" name="template_id" value="'.$id.'"><input type="hidden" name="file_id" value="'.(int)$tf['id'].'"><button class="icon-btn danger-text">×</button></form></div>';echo '</div></aside></div>';
}
function render_search(PDO $db,int $uid,string $q): void {
    echo '<div class="page-head compact"><div><p class="eyebrow">Search</p><h1>جست‌وجو</h1><p class="muted">نتیجه برای «'.e($q).'»</p></div></div><div class="search-results">';
    if($q===''){echo '<div class="empty">عبارت جست‌وجو را وارد کن.</div>';return;}
    $like='%'.$q.'%';$results=[];
    $queries=[
        ['note','SELECT id,title,body snippet,updated_at FROM notes WHERE user_id=? AND is_archived=0 AND (title LIKE ? OR body LIKE ?) ORDER BY updated_at DESC LIMIT 20'],
        ['checklist','SELECT c.id,c.title,c.description snippet,c.updated_at FROM checklists c WHERE c.user_id=? AND c.is_archived=0 AND (c.title LIKE ? OR c.description LIKE ? OR EXISTS(SELECT 1 FROM checklist_items ci WHERE ci.checklist_id=c.id AND (ci.content LIKE ? OR ci.link_url LIKE ?))) ORDER BY c.updated_at DESC LIMIT 20'],
        ['project','SELECT p.id,p.title,p.description snippet,p.updated_at FROM projects p WHERE p.user_id=? AND p.is_archived=0 AND (p.title LIKE ? OR p.description LIKE ? OR p.project_url LIKE ? OR p.admin_url LIKE ? OR p.repository_url LIKE ? OR p.current_version LIKE ? OR p.tech_stack LIKE ? OR p.client_name LIKE ? OR p.tags LIKE ? OR EXISTS(SELECT 1 FROM project_stages ps WHERE ps.project_id=p.id AND (ps.title LIKE ? OR ps.description LIKE ? OR ps.link_url LIKE ?))) ORDER BY p.updated_at DESC LIMIT 20'],
        ['link','SELECT l.id,l.title,l.description snippet,l.updated_at FROM links l WHERE l.user_id=? AND (l.title LIKE ? OR l.url LIKE ? OR l.folder LIKE ? OR l.description LIKE ? OR EXISTS(SELECT 1 FROM link_tag_map lm JOIN link_tags lt ON lt.id=lm.tag_id WHERE lm.link_id=l.id AND lt.name LIKE ?)) ORDER BY l.updated_at DESC LIMIT 20']
    ];
    foreach($queries as [$type,$sql]){
        $s=$db->prepare($sql);
        if($type==='note')$params=[$uid,$like,$like];
        elseif($type==='checklist')$params=[$uid,$like,$like,$like,$like];
        elseif($type==='project')$params=array_merge([$uid],array_fill(0,12,$like));
        else $params=[$uid,$like,$like,$like,$like,$like];
        $s->execute($params);foreach($s as $r){$r['type']=$type;$results[]=$r;}
    }
    usort($results,fn($a,$b)=>strcmp($b['updated_at'],$a['updated_at']));
    if(!$results){echo '<div class="empty">نتیجه‌ای پیدا نشد.</div>';return;}
    foreach($results as $r){$label=['note'=>'یادداشت','checklist'=>'چک‌لیست','project'=>'پروژه','link'=>'پیوند'][$r['type']];$rawSnippet=$r['type']==='note'?note_plain_text((string)$r['snippet']):trim(preg_replace('/\s+/u',' ',$r['snippet']));$snippet=text_substr($rawSnippet,0,180);echo '<a class="search-result" href="'.url($r['type'],['id'=>$r['id']]).'"><span class="badge">'.$label.'</span><div><h3>'.e($r['title']).'</h3><p>'.e($snippet).'</p></div><time>'.e(fa_date($r['updated_at'])).'</time><span>←</span></a>';}
    echo '</div>';
}

function render_bulk(PDO $db,int $uid): void {
    $type=(string)($_GET['type']??'project');if(!in_array($type,['project','note','checklist','link','template'],true))$type='project';
    $map=['project'=>['projects','پروژه‌ها'],'note'=>['notes','یادداشت‌ها'],'checklist'=>['checklists','چک‌لیست‌ها'],'link'=>['links','پیوندها'],'template'=>['workflow_templates','قالب‌ها']];[$table,$label]=$map[$type];
    $arch=in_array($type,['project','note','checklist'],true)?' AND is_archived=0':'';$q=$db->prepare("SELECT id,title,updated_at FROM $table WHERE user_id=?$arch ORDER BY updated_at DESC LIMIT 500");$q->execute([$uid]);$rows=$q->fetchAll();
    echo '<div class="page-head compact"><div><p class="eyebrow">Bulk Actions</p><h1>مدیریت گروهی</h1><p class="muted">چند مورد را انتخاب و یکجا آرشیو یا به سطل زباله منتقل کن.</p></div></div><div class="filter-chips">';foreach($map as$k=>$m)echo '<a class="'.($type===$k?'active':'').'" href="'.url('bulk',['type'=>$k]).'">'.e($m[1]).'</a>';echo '</div><form method="post" class="panel bulk-panel">'.csrf_field().'<input type="hidden" name="action" value="bulk_action"><input type="hidden" name="entity_type" value="'.e($type).'"><div class="section-head"><div><h2>'.e($label).'</h2><small class="muted">حداکثر ۵۰۰ مورد اخیر</small></div><label class="check-line"><input type="checkbox" data-bulk-select-all> انتخاب همه</label></div><div class="bulk-list">';
    if(!$rows)echo '<div class="empty">موردی وجود ندارد.</div>';foreach($rows as$r)echo '<label class="bulk-row"><input type="checkbox" name="ids[]" value="'.(int)$r['id'].'"><span><b>'.e($r['title']).'</b><small>'.e(fa_digits(fa_date($r['updated_at']))).'</small></span></label>';echo '</div><div class="bulk-actions">';if(in_array($type,['project','note','checklist'],true))echo '<button class="btn ghost" name="operation" value="archive">آرشیو انتخاب‌ها</button>';echo '<button class="btn danger" name="operation" value="trash" onclick="return confirm(\'موارد انتخاب‌شده به سطل زباله منتقل شوند؟\')">انتقال به سطل زباله</button></div></form>';
}

function render_settings(PDO $db,int $uid,array $config): void {
    $stmt=$db->prepare('SELECT username,display_name,created_at,last_login_at FROM users WHERE id=?');$stmt->execute([$uid]);$u=$stmt->fetch();
    $storage=storage_status($config);
    $storageClass=($storage['outside_webroot']&&$storage['writable'])?'secure':'warning';
    $storageLabel=$storage['outside_webroot']?'خارج از public_html':'داخل Web Root';
    echo '<div class="page-head compact"><div><p class="eyebrow">Settings</p><h1>تنظیمات</h1><p class="muted">حساب، امنیت و فضای نگهداری برنامه</p></div></div><div class="settings-grid"><section class="panel"><h2>مشخصات حساب</h2><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="save_profile"><label>نام نمایشی<input name="display_name" value="'.e($u['display_name']).'" required></label><label>نام کاربری<input name="username" value="'.e($u['username']).'" required minlength="3" autocomplete="username"></label><button class="btn primary">ذخیره مشخصات</button></form><div class="account-meta"><span>ساخته شده</span><b>'.e(fa_date($u['created_at'])).'</b><span>آخرین ورود</span><b>'.e(fa_date($u['last_login_at'])).'</b></div></section><section class="panel"><h2>تغییر رمز عبور</h2><form method="post" class="stack">'.csrf_field().'<input type="hidden" name="action" value="change_password"><label>رمز فعلی<input type="password" name="current_password" autocomplete="current-password" required></label><label>رمز جدید<input type="password" name="new_password" minlength="8" autocomplete="new-password" required></label><label>تکرار رمز جدید<input type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></label><button class="btn primary">تغییر رمز</button></form><div class="security-note">برای استفاده اینترنتی، برنامه را حتماً پشت HTTPS اجرا کن.</div></section><section class="panel storage-panel wide"><div class="section-head"><div><p class="eyebrow">Private Storage</p><h2>فضای امن برنامه</h2></div><span class="storage-pill '.$storageClass.'">'.e($storageLabel).'</span></div><p class="muted">دیتابیس، ZIP پروژه‌ها و فایل‌های موقت آپلود از نسخه 1.2.3 بیرون از مسیر عمومی وب نگهداری می‌شوند.</p><div class="storage-paths"><div><span>مسیر داده‌ها</span><code>'.e($storage['data_path']).'</code></div><div><span>دیتابیس</span><code>'.e($storage['db_path']).'</code></div><div><span>فایل‌های پروژه</span><code>'.e($storage['upload_path']).'</code></div></div><div class="security-note '.(!$storage['outside_webroot']?'warn':'').'">'.($storage['outside_webroot']?'✓ مسیر داده‌ها از طریق URL عمومی قابل دسترسی نیست.':'⚠ مسیر داده‌ها هنوز داخل Web Root تشخیص داده شده؛ MININOTE_DATA_PATH را به مسیری بیرون از public_html تغییر بده.').'</div></section></div>';
    $checks=[
        ['PHP',PHP_VERSION,version_compare(PHP_VERSION,'8.0','>=')],
        ['SQLite',extension_loaded('pdo_sqlite')?'فعال':'غیرفعال',extension_loaded('pdo_sqlite')],
        ['cURL',function_exists('curl_init')?'فعال':'غیرفعال',function_exists('curl_init')],
        ['Storage',$storage['writable']?'قابل نوشتن':'غیرقابل نوشتن',(bool)$storage['writable']],
        ['خارج از public_html',$storage['outside_webroot']?'بله':'خیر',(bool)$storage['outside_webroot']],
        ['Rewrite','.htaccess موجود',is_file(__DIR__.'/.htaccess')],
    ];
    echo '<section class="panel wide system-health"><div class="section-head"><div><p class="eyebrow">Diagnostics</p><h2>وضعیت سیستم</h2></div></div><div class="health-check-grid">';foreach($checks as[$n,$v,$ok])echo '<div class="health-check '.($ok?'ok':'bad').'"><span>'.($ok?'✓':'!').'</span><div><b>'.e($n).'</b><small>'.e($v).'</small></div></div>';echo '</div><p class="muted mini-copy">محدودیت PHP آپلود: upload_max_filesize='.e((string)ini_get('upload_max_filesize')).' · post_max_size='.e((string)ini_get('post_max_size')).' · حافظه='.e((string)ini_get('memory_limit')).'</p></section>';
    echo '<section class="panel palette-settings wide"><div class="section-head"><div><p class="eyebrow">Appearance</p><h2>قالب‌های رنگی</h2></div></div><p class="muted">روشن و تیره مستقل‌اند؛ پالت فقط رنگ اصلی رابط را تغییر می‌دهد.</p><div class="palette-grid"><button type="button" data-palette-choice="indigo"><i class="swatch indigo"></i><b>ایندیگو</b></button><button type="button" data-palette-choice="ocean"><i class="swatch ocean"></i><b>اقیانوسی</b></button><button type="button" data-palette-choice="forest"><i class="swatch forest"></i><b>زمردی</b></button><button type="button" data-palette-choice="rose"><i class="swatch rose"></i><b>رز</b></button><button type="button" data-palette-choice="amber"><i class="swatch amber"></i><b>کهربایی</b></button></div></section>';
    $backups=professional_backup_files($config);$versionsQ=$db->prepare('SELECT * FROM entity_versions WHERE user_id=? ORDER BY id DESC LIMIT 20');$versionsQ->execute([$uid]);$versions=$versionsQ->fetchAll();
    echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Backup & Restore</p><h2>پشتیبان‌گیری امن</h2></div><form method="post">'.csrf_field().'<input type="hidden" name="action" value="create_backup"><button class="btn primary">＋ ساخت Backup</button></form></div><p class="muted">Backup شامل دیتابیس و فایل‌های خصوصی پروژه است و خارج از public_html ذخیره می‌شود.</p><div class="backup-list">';
    if(!$backups)echo '<div class="empty small">هنوز Backup ساخته نشده.</div>';foreach(array_slice($backups,0,10) as$b){echo '<div class="backup-row"><div><b>'.e($b['name']).'</b><small>'.e(format_bytes($b['size'])).' · '.e(fa_digits(date('Y/m/d H:i',$b['mtime']))).'</small></div><div class="file-actions"><a class="btn mini ghost" href="backup.php?name='.rawurlencode($b['name']).'">⇩ دانلود</a><form method="post" onsubmit="return confirm(\'این Backup حذف شود؟\')">'.csrf_field().'<input type="hidden" name="action" value="delete_backup"><input type="hidden" name="backup_name" value="'.e($b['name']).'"><button class="btn mini danger">حذف</button></form></div></div>';}
    echo '</div><div class="security-note">Restore خودکار ZIP در این نسخه عمداً فعال نشده است؛ برای جلوگیری از بازنویسی ناخواسته داده زنده، بازیابی کامل طبق UPGRADE.md انجام می‌شود.</div></section>';
    echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Version History</p><h2>تاریخچه نسخه‌ها</h2></div><span class="badge">'.fa_digits(count($versions)).'</span></div><p class="muted">پیش از ویرایش یادداشت، پروژه، چک‌لیست، قالب و پیوند یک Snapshot ایجاد می‌شود. ۲۰ نسخه اخیر اینجا دیده می‌شوند.</p><div class="version-list">';
    if(!$versions)echo '<div class="empty small">هنوز Snapshotی ثبت نشده.</div>';foreach($versions as$v){$labels=['note'=>'یادداشت','project'=>'پروژه','checklist'=>'چک‌لیست','template'=>'قالب','link'=>'پیوند'];echo '<div class="version-row"><div><b>'.e($v['title']?:'بدون عنوان').'</b><small>'.e($labels[$v['entity_type']]??$v['entity_type']).' · '.e(fa_digits(fa_date($v['created_at']))).'</small></div><form method="post" onsubmit="return confirm(\'نسخه انتخاب‌شده جایگزین نسخه فعلی شود؟ قبل از Restore یک Snapshot از وضعیت فعلی ساخته می‌شود.\')">'.csrf_field().'<input type="hidden" name="action" value="restore_entity_version"><input type="hidden" name="version_id" value="'.(int)$v['id'].'"><button class="btn mini ghost">بازگردانی</button></form></div>';}
    echo '</div></section>';
    echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Security Review</p><h2>بررسی امنیت انتشار</h2></div></div><div class="health-check-grid">';foreach(professional_security_checks($config) as[$n,$v,$ok])echo '<div class="health-check '.($ok?'ok':'bad').'"><span>'.($ok?'✓':'!').'</span><div><b>'.e($n).'</b><small>'.e($v).'</small></div></div>';echo '</div><p class="muted mini-copy">برای انتشار عمومی، SECURITY.md و UPGRADE.md را نیز مرور کن.</p></section>';


}
function render_archive(PDO $db,int $uid): void {
    echo '<div class="page-head compact"><div><p class="eyebrow">Archive</p><h1>آرشیو</h1><p class="muted">موارد آرشیوشده حذف نشده‌اند و قابل بازگردانی هستند.</p></div></div><div class="recent-list">';$count=0;
    foreach([['notes','note','toggle_note_pin'],['checklists','checklist',''],['projects','project','']] as [$table,$type,$unused]){$s=$db->prepare("SELECT * FROM $table WHERE user_id=? AND is_archived=1 ORDER BY updated_at DESC");$s->execute([$uid]);foreach($s as $r){$count++;$action=['note'=>'archive_note','checklist'=>'archive_checklist','project'=>'archive_project'][$type];echo '<div class="archive-row"><a href="'.url($type,['id'=>$r['id']]).'"><b>'.e($r['title']).'</b><small>'.e(fa_date($r['updated_at'])).'</small></a><form method="post">'.csrf_field().'<input type="hidden" name="action" value="'.$action.'"><input type="hidden" name="id" value="'.$r['id'].'"><button class="btn ghost">بازگردانی</button></form></div>';}}
    if(!$count) echo '<div class="empty">آرشیو خالی است.</div>'; echo '</div>';
    $tq=$db->prepare('SELECT * FROM trash_bin WHERE user_id=? ORDER BY id DESC');$tq->execute([$uid]);$trash=$tq->fetchAll();$labels=['note'=>'یادداشت','project'=>'پروژه','checklist'=>'چک‌لیست','template'=>'قالب','link'=>'پیوند'];
    echo '<section class="panel wide professional-tools"><div class="section-head"><div><p class="eyebrow">Trash</p><h2>سطل زباله</h2><p class="muted">حذف‌های اصلی ابتدا Snapshot می‌شوند و از اینجا قابل بازیابی‌اند.</p></div><span class="badge">'.fa_digits(count($trash)).'</span></div><div class="version-list">';
    if(!$trash)echo '<div class="empty small">سطل زباله خالی است.</div>';foreach($trash as$tr){echo '<div class="version-row"><div><b>'.e($tr['title']?:'بدون عنوان').'</b><small>'.e($labels[$tr['entity_type']]??$tr['entity_type']).' · حذف: '.e(fa_digits(fa_date($tr['deleted_at']))).'</small></div><div class="file-actions"><form method="post">'.csrf_field().'<input type="hidden" name="action" value="restore_trash"><input type="hidden" name="trash_id" value="'.(int)$tr['id'].'"><button class="btn mini ghost">بازگردانی</button></form><form method="post" onsubmit="return confirm(\'Snapshot برای همیشه حذف شود؟ این کار قابل بازگشت نیست.\')">'.csrf_field().'<input type="hidden" name="action" value="purge_trash"><input type="hidden" name="trash_id" value="'.(int)$tr['id'].'"><button class="btn mini danger">حذف دائمی</button></form></div></div>';}
    echo '</div></section>';
}

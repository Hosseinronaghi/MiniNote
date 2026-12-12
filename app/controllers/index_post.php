<?php
/** MiniNote v1.6.0 — POST controller, loaded only for POST requests. */
    function controller_media_module(string $type): string
    {
        return match($type){'project','project_stage','project_template_item','project_checklist_item','project_supplement'=>'projects','template','template_stage'=>'templates','checklist','checklist_item'=>'checklists','note'=>'notes','link'=>'links',default=>''};
    }
    function controller_module_allowed(PDO $db,int $uid,string $module,string $ability): bool
    {
        return $module!==''&&module_is_enabled($db,$module,user_is_admin($db,$uid))&&advanced_module_can($db,$uid,$module,$ability);
    }
    function controller_source_applied_to_project(PDO $db,string $source,int $id): bool
    {
        if($id<1)return false;
        $sql=match($source){'checklist'=>'SELECT 1 FROM project_stage_checklist_links WHERE checklist_id=? LIMIT 1','template'=>'SELECT 1 FROM project_stage_template_links WHERE template_id=? LIMIT 1',default=>''};
        if($sql==='')return false;$q=$db->prepare($sql);$q->execute([$id]);return (bool)$q->fetchColumn();
    }
// When Content-Length exceeds post_max_size PHP empties both $_POST and $_FILES.
    // Detect it before CSRF validation so uploads do not fail silently.
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postLimit = ini_size_to_bytes(ini_get('post_max_size'));
    if ($contentLength > 0 && $postLimit > 0 && $postLimit !== PHP_INT_MAX && $contentLength > $postLimit && empty($_POST) && empty($_FILES)) {
        flash('آپلود انجام نشد: حجم درخواست از محدودیت post_max_size هاست ('.e((string)(ini_get('post_max_size') ?: 'نامشخص')).') بیشتر است. فایل کوچک‌تر انتخاب کن یا محدودیت PHP هاست را افزایش بده.', 'error');
        $backId = (int)($_GET['id'] ?? 0);
        if(($_GET['page']??null)==='note')redirect(url('note',$backId?['id'=>$backId]:[]));
        redirect($backId ? url('project', ['id'=>$backId]) : url('projects'));
    }
    verify_csrf();

    if ($action === 'setup' && user_count($db) === 0) {
        $requiredSetupToken=(string)($config['setup_token']??'');$providedSetupToken=(string)($_POST['setup_token']??'');
        if(strlen($requiredSetupToken)<32){usleep(250000);flash('برای راه‌اندازی، MININOTE_SETUP_TOKEN باید حداقل ۳۲ کاراکتر تصادفی داشته باشد.','error');redirect('index.php?page=setup');}
        if($requiredSetupToken!==''){
            $setupTokenValid=hash_equals($requiredSetupToken,$providedSetupToken);
            if(!$setupTokenValid){
                if(security_attempt_limited($db,$config,'setup','bootstrap',100000,12,1800)){flash('تلاش‌های راه‌اندازی بیش از حد بوده است؛ کمی بعد دوباره امتحان کن.','error');redirect('index.php?page=setup');}
                security_record_attempt($db,$config,'setup','bootstrap',false);usleep(250000);flash('کد راه‌اندازی معتبر نیست.','error');redirect('index.php?page=setup');
            }
            security_record_attempt($db,$config,'setup','bootstrap',true);
        }
        $displayName = normalize_display_name((string)($_POST['display_name'] ?? ''));
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($displayName === '' || !valid_username($username) || text_len($password) < 8) {
            flash('نام، نام کاربری حداقل ۳ حرف و رمز حداقل ۸ کاراکتر لازم است.', 'error');
            redirect('index.php?page=setup');
        }
        try {
            db_begin_write_transaction($db);
            if((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn()>0){$db->rollBack();redirect('login.php');}
            $stmt = $db->prepare("INSERT INTO users(username,password_hash,display_name,created_at,updated_at,role,is_active) VALUES(?,?,?,?,?,'admin',1)");
            $created=now();
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $displayName, $created, $created]);
            $newUid=(int)$db->lastInsertId();$rq=$db->prepare("SELECT id FROM roles WHERE role_key='admin' LIMIT 1");$rq->execute();$adminRole=(int)$rq->fetchColumn();if($newUid>0&&$adminRole>0)$db->prepare('INSERT OR REPLACE INTO user_role_map(user_id,role_id,created_at,updated_at) VALUES(?,?,?,?)')->execute([$newUid,$adminRole,$created,$created]);
            $db->commit();
            login_user($db, $username, $password);
            flash('دفتر شخصی شما ساخته شد.');
            redirect(url('dashboard'));
        } catch (Throwable $e) {
            if($db->inTransaction())$db->rollBack();
            flash('این نام کاربری قابل استفاده نیست.', 'error');
            redirect('index.php?page=setup');
        }
    }


    if ($action === 'submit_stage_comment') {
        if(trim((string)($_POST['website']??''))!=='') redirect('index.php');
        $stageId=(int)($_POST['stage_id']??0);$message=trim((string)($_POST['message']??''));
        $q=$db->prepare('SELECT ps.*,p.user_id,p.allow_stage_comments FROM project_stages ps JOIN projects p ON p.id=ps.project_id JOIN users u ON u.id=p.user_id AND u.is_active=1 WHERE ps.id=?');$q->execute([$stageId]);$st=$q->fetch();
        $return='index.php';$allowed=false;
        $shareToken=trim((string)($_POST['share_token']??''));$slug=trim((string)($_POST['public_slug']??''));
        if($st){$allowed=$st['allow_comments']===null?(int)$st['allow_stage_comments']===1:(int)$st['allow_comments']===1;}
        if($shareToken!==''){$shareToken=preg_replace('/[^A-Za-z0-9_-]/','',$shareToken);$sq=$db->prepare("SELECT * FROM public_shares WHERE token=? AND entity_type='project' AND entity_id=? AND is_active=1 LIMIT 1");$sq->execute([$shareToken,(int)($st['project_id']??0)]);$shr=$sq->fetch();if(!$shr||!module_public_enabled($db,'projects')||!public_share_access_granted($shr))$allowed=false;$return=public_share_url($shareToken);}
        elseif($slug!==''){$lq=$db->prepare("SELECT * FROM public_listings WHERE entity_type='project' AND entity_id=? AND public_slug=? LIMIT 1");$lq->execute([(int)($st['project_id']??0),$slug]);$listing=$lq->fetch();$published=false;if($listing&&module_public_enabled($db,'projects')){$entity=public_entity_row($db,'project',(int)$listing['entity_id'],(int)$listing['user_id']);$published=$entity&&((int)$listing['is_public']===1||public_section_allows_row($db,'project',$entity));}if(!$published)$allowed=false;$return=public_item_url('project',$slug);}
        else $allowed=false;
        if(!$allowed||!$st||text_len($message)<2){flash('ارسال نظر برای این مرحله فعال نیست یا متن معتبر نیست.','error');redirect($return);}
        $ipHash=public_feedback_hash($config);$cut=date('Y-m-d H:i:s',time()-600);$rate=$db->prepare('SELECT COUNT(*) FROM project_stage_comments WHERE ip_hash=? AND created_at>=?');$rate->execute([$ipHash,$cut]);if((int)$rate->fetchColumn()>=5){flash('تعداد نظرها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.','error');redirect($return);}
        $db->prepare("INSERT INTO project_stage_comments(project_id,stage_id,user_id,sender_name,contact,message,status,ip_hash,created_at,updated_at) VALUES(?,?,?,?,?,?,'pending',?,?,?)")->execute([(int)$st['project_id'],$stageId,(int)$st['user_id'],text_substr(trim((string)($_POST['sender_name']??'')),0,80),text_substr(trim((string)($_POST['contact']??'')),0,160),text_substr($message,0,2500),$ipHash,now(),now()]);
        flash('نظر برای بررسی ارسال شد.');redirect($return);
    }

    if ($action === 'login') {
        $loginName=trim((string)($_POST['username']??''));
        if(security_attempt_limited($db,$config,'login',$loginName,8,30,900)){
            flash('تلاش‌های ناموفق زیادی ثبت شده است؛ ۱۵ دقیقه بعد دوباره امتحان کن.','error');redirect('login.php');
        }
        if (login_user($db, $loginName, (string)($_POST['password'] ?? ''))) {
            security_record_attempt($db,$config,'login',$loginName,true);
            redirect(url('dashboard'));
        }
        security_record_attempt($db,$config,'login',$loginName,false);usleep(350000);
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
        if($owner<1||!public_user_has_link_suggestion_surface($db,$owner)||$url===''||$title===''){flash('عنوان و آدرس معتبر لازم است یا دریافت پیشنهاد برای این صفحه فعال نیست.','error');redirect(public_collection_url('link'));}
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


    if($action==='share_unlock'){
        $token=preg_replace('/[^A-Za-z0-9_-]/','',trim((string)($_POST['token']??'')));$password=(string)($_POST['share_password']??'');
        if($token===''||security_attempt_limited($db,$config,'share_unlock',$token,10,40,900)){flash('تلاش‌های زیادی ثبت شده است؛ کمی بعد دوباره امتحان کن.','error');redirect($token!==''?public_share_url($token):'index.php');}
        $q=$db->prepare('SELECT * FROM public_shares WHERE token=? AND is_active=1 LIMIT 1');$q->execute([$token]);$share=$q->fetch();
        $ok=$share&&public_share_is_current($share)&&!empty($share['password_hash'])&&password_verify($password,(string)$share['password_hash']);
        security_record_attempt($db,$config,'share_unlock',$token,(bool)$ok);
        if($ok){$_SESSION['share_unlocked'][$token]=['at'=>time(),'proof'=>hash('sha256',$token."\0".(string)$share['password_hash'])];flash('لینک باز شد.');}else{flash('رمز اشتراک درست نیست.','error');}redirect(public_share_url($token));
    }

    $user = require_auth();
    $uid = (int)$user['id'];

    if ($action === 'clear_error_logs') {
        if (!user_is_admin($db, $uid)) { flash('دسترسی مدیر لازم است.', 'error'); redirect(url('settings',['tab'=>'logs'])); }
        $count = mininote_clear_error_logs($config);
        flash('فایل‌های لاگ خطا پاک شدند: '.fa_digits($count));
        redirect(url('settings',['tab'=>'logs']));
    }

    maintenance_post($db,$uid,$config,$action);
    favorite_post($db,$uid,$config,$action);
    $actionModule=module_key_for_action($action);
    if($actionModule!==null && !module_is_enabled($db,$actionModule,user_is_admin($db,$uid))){flash('این بخش توسط مدیر غیرفعال شده است.','error');redirect(url('dashboard'));}
    if($actionModule!==null && !advanced_module_can($db,$uid,$actionModule,advanced_action_ability($action,$_POST))){flash('نقش شما اجازه انجام این عملیات را ندارد.','error');redirect(url('dashboard'));}

    // Actions whose module is selected from request data, plus cross-module
    // operations, must not bypass role permissions merely because their action
    // name is generic (share/restore/bulk) or mentions only one side.
    $requiredModules=[];
    if(in_array($action,['share_enable','share_regenerate','share_update','share_disable','public_listing_save'],true)){
        $requiredModules[]= [controller_media_module((string)($_POST['entity_type']??'')),'publish'];
    }
    if($action==='public_section_save')$requiredModules[]=[public_entity_module((string)($_POST['entity_type']??'')),'publish'];
    if(in_array($action,['restore_trash','purge_trash'],true)){
        $guard=$db->prepare('SELECT entity_type FROM trash_bin WHERE id=? AND user_id=?');$guard->execute([(int)($_POST['trash_id']??0),$uid]);$guardType=(string)$guard->fetchColumn();
        if($guardType!=='')$requiredModules[]=[controller_media_module($guardType),$action==='purge_trash'?'delete':'create'];
    }
    if($action==='restore_entity_version'){
        $guard=$db->prepare('SELECT entity_type FROM entity_versions WHERE id=? AND user_id=?');$guard->execute([(int)($_POST['version_id']??0),$uid]);$guardType=(string)$guard->fetchColumn();
        if($guardType!=='')$requiredModules[]=[controller_media_module($guardType),'edit'];
    }
    if($action==='bulk_action'){
        $requiredModules[]=[controller_media_module((string)($_POST['entity_type']??'')),(string)($_POST['operation']??'')==='trash'?'delete':'edit'];
    }
    if($action==='add_stage_dependency')$requiredModules[]=['projects','create'];
    if($action==='delete_stage_dependency')$requiredModules[]=['projects','delete'];
    if(in_array($action,['link_note_to_project_stage','create_note_for_project_stage','unlink_note_from_project_stage'],true))$requiredModules[]=['projects','edit'];
    if($action==='toggle_project_stage_note_public'){$requiredModules[]=['projects','publish'];$requiredModules[]=['notes','publish'];}
    if(in_array($action,['link_template_to_project','unlink_template_from_project','link_checklist_to_project','unlink_checklist_from_project','apply_template_to_project_stage','apply_checklist_to_project_stage','toggle_project_template_item','detach_project_template_item','reconnect_project_template_item','toggle_project_checklist_item','detach_project_checklist_item','reconnect_project_checklist_item'],true))$requiredModules[]=['projects','edit'];
    if(in_array($action,['link_template_to_project','unlink_template_from_project','toggle_project_template_item'],true))$requiredModules[]=['templates','edit'];
    if(in_array($action,['apply_template_to_project_stage','detach_project_template_item','reconnect_project_template_item'],true))$requiredModules[]=['templates','view'];
    if($action==='add_project_stage'){
        $source=(string)($_POST['stage_source']??'manual');if($source==='template')$requiredModules[]=['templates','view'];elseif($source==='checklist')$requiredModules[]=['checklists','view'];
    }
    if(in_array($action,['save_template','save_checklist'],true)){
        $postedProject=(int)($_POST['project_id']??0);$currentProject=0;$entityId=(int)($_POST['id']??0);
        if($entityId>0){$table=$action==='save_template'?'workflow_templates':'checklists';$q=$db->prepare("SELECT COALESCE(project_id,0) FROM $table WHERE id=? AND user_id=?");$q->execute([$entityId,$uid]);$currentProject=(int)$q->fetchColumn();}
        if($postedProject>0||$currentProject>0)$requiredModules[]=['projects','edit'];
    }
    $sourceType='';$sourceId=0;
    if(in_array($action,['add_checklist_item','import_checklist_text','delete_checklist'],true)){$sourceType='checklist';$sourceId=(int)($_POST[$action==='delete_checklist'?'id':'checklist_id']??0);}
    elseif(in_array($action,['toggle_checklist_item','edit_checklist_item','delete_checklist_item'],true)){$sourceType='checklist';$q=$db->prepare('SELECT checklist_id FROM checklist_items WHERE id=?');$q->execute([(int)($_POST['item_id']??0)]);$sourceId=(int)$q->fetchColumn();}
    elseif(in_array($action,['add_template_stage','delete_template'],true)){$sourceType='template';$sourceId=(int)($_POST[$action==='add_template_stage'?'template_id':'id']??0);}
    elseif(in_array($action,['edit_template_stage','toggle_template_stage','delete_template_stage'],true)){$sourceType='template';$q=$db->prepare('SELECT template_id FROM workflow_template_stages WHERE id=?');$q->execute([(int)($_POST['stage_id']??0)]);$sourceId=(int)$q->fetchColumn();}
    if($sourceType!==''&&controller_source_applied_to_project($db,$sourceType,$sourceId))$requiredModules[]=['projects','edit'];
    if($action==='attach_template_file'||$action==='attach_note_media')$requiredModules[]=['files','view'];
    if($action==='file_visibility'){
        if((string)($_POST['source']??'library')==='project')$requiredModules[]=['projects',(string)($_POST['visibility']??'private')==='private'?'edit':'publish'];
        if((string)($_POST['visibility']??'private')!=='private')$requiredModules[]=['files','publish'];
    }
    if($action==='inbox_to_note'){$requiredModules[]=['inbox','edit'];$requiredModules[]=['notes','create'];}
    if($action==='create_project_from_template')$requiredModules[]=['templates','view'];
    if($action==='import_bookmarks')$requiredModules[]=['links','create'];
    if($action==='merge_duplicate_links')$requiredModules[]=['links','delete'];
    if($action==='link_suggestion_approve'){$requiredModules[]=['feedback','edit'];$requiredModules[]=['links','create'];}
    foreach($requiredModules as[$requiredModule,$requiredAbility]){
        if(!controller_module_allowed($db,$uid,$requiredModule,$requiredAbility)){flash('نقش شما اجازه انجام این عملیات را ندارد.','error');redirect(url('dashboard'));}
    }

    // v1.4.1 — multi-user administration. Only administrators can manage accounts.
    if (in_array($action, ['create_user','update_user','reset_user_password','toggle_user_active','delete_user'], true)) {
        if (!user_is_admin($db, $uid)) { flash('دسترسی مدیریت کاربران مجاز نیست.','error'); redirect(url('dashboard')); }
        if ($action === 'create_user') {
            $displayName=normalize_display_name((string)($_POST['display_name']??'')); $username=trim((string)($_POST['username']??'')); $password=(string)($_POST['password']??''); $role=(string)($_POST['role']??'user');
            if(!in_array($role,['admin','user'],true))$role='user';
            if($displayName===''||!valid_username($username)||text_len($password)<8){flash('نام نمایشی، نام کاربری معتبر ۳ تا ۶۴ نویسه و رمز حداقل ۸ کاراکتر لازم است.','error');redirect(url('users'));}
            try{db_begin_write_transaction($db);$ts=now();$db->prepare("INSERT INTO users(username,password_hash,display_name,created_at,updated_at,role,is_active) VALUES(?,?,?,?,?,?,1)")->execute([$username,password_hash($password,PASSWORD_DEFAULT),$displayName,$ts,$ts,$role]);$newUid=(int)$db->lastInsertId();$rk=$role==='admin'?'admin':'member';$rr=$db->prepare('SELECT id FROM roles WHERE role_key=?');$rr->execute([$rk]);$rid=(int)$rr->fetchColumn();if($rid<1)throw new RuntimeException('role missing');$db->prepare('INSERT INTO user_role_map(user_id,role_id,created_at,updated_at) VALUES(?,?,?,?)')->execute([$newUid,$rid,$ts,$ts]);$db->commit();flash('کاربر جدید ساخته شد.');}catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('نام کاربری تکراری یا نامعتبر است.','error');}
            redirect(url('users'));
        }
        $targetId=(int)($_POST['user_id']??0); $q=$db->prepare('SELECT * FROM users WHERE id=?');$q->execute([$targetId]);$target=$q->fetch();
        if(!$target){flash('کاربر پیدا نشد.','error');redirect(url('users'));}
        if($action==='update_user'){
            $displayName=normalize_display_name((string)($_POST['display_name']??''));$username=trim((string)($_POST['username']??''));$role=(string)($_POST['role']??'user');if(!in_array($role,['admin','user'],true))$role='user';
            if($displayName===''||!valid_username($username)){flash('نام نمایشی و نام کاربری معتبر لازم است.','error');redirect(url('users'));}
            $lastAdminBlocked=false;
            try{
                db_begin_write_transaction($db);$freshQ=$db->prepare('SELECT role,is_active FROM users WHERE id=?');$freshQ->execute([$targetId]);$freshTarget=$freshQ->fetch();if(!$freshTarget)throw new RuntimeException('user missing');
                if(($freshTarget['role']??'user')==='admin'&&$role!=='admin'&&!empty($freshTarget['is_active'])){$admins=(int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();if($admins<=1){$lastAdminBlocked=true;throw new RuntimeException('last admin');}}
                $ts=now();$db->prepare('UPDATE users SET display_name=?,username=?,role=?,updated_at=? WHERE id=?')->execute([$displayName,$username,$role,$ts,$targetId]);$rr=$db->prepare('SELECT id FROM roles WHERE role_key=?');$rr->execute([$role==='admin'?'admin':'member']);$rid=(int)$rr->fetchColumn();if($rid<1)throw new RuntimeException('role missing');$db->prepare('INSERT OR REPLACE INTO user_role_map(user_id,role_id,created_at,updated_at) VALUES(?,?,COALESCE((SELECT created_at FROM user_role_map WHERE user_id=?),?),?)')->execute([$targetId,$rid,$targetId,$ts,$ts]);$db->commit();
                if($targetId===$uid){$_SESSION['user']['display_name']=$displayName;$_SESSION['user']['username']=$username;$_SESSION['user']['role']=$role;}flash('مشخصات کاربر ذخیره شد.');
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash($lastAdminBlocked?'آخرین مدیر فعال را نمی‌توان به کاربر عادی تبدیل کرد.':'نام کاربری تکراری یا نامعتبر است.','error');}
            redirect(url('users'));
        }
        if($action==='reset_user_password'){ $password=(string)($_POST['password']??''); if(text_len($password)<8){flash('رمز جدید باید حداقل ۸ کاراکتر باشد.','error');}else{$db->prepare('UPDATE users SET password_hash=?,session_version=session_version+1,updated_at=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),now(),$targetId]);flash('رمز کاربر تغییر کرد و نشست‌های قبلی او باطل شدند.');}redirect(url('users')); }
        if($action==='toggle_user_active'){
            if($targetId===$uid){flash('نمی‌توانی حسابی را که با آن وارد شده‌ای غیرفعال کنی.','error');redirect(url('users'));}
            $lastAdminBlocked=false;$next=0;
            try{db_begin_write_transaction($db);$freshQ=$db->prepare('SELECT role,is_active FROM users WHERE id=?');$freshQ->execute([$targetId]);$freshTarget=$freshQ->fetch();if(!$freshTarget)throw new RuntimeException('user missing');$next=!empty($freshTarget['is_active'])?0:1;if(!$next&&($freshTarget['role']??'user')==='admin'){$admins=(int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();if($admins<=1){$lastAdminBlocked=true;throw new RuntimeException('last admin');}}$db->prepare('UPDATE users SET is_active=?,session_version=session_version+1,updated_at=? WHERE id=?')->execute([$next,now(),$targetId]);$db->commit();flash($next?'کاربر فعال شد.':'کاربر غیرفعال شد.');}
            catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash($lastAdminBlocked?'آخرین مدیر فعال را نمی‌توان غیرفعال کرد.':'تغییر وضعیت کاربر انجام نشد.','error');}redirect(url('users'));
        }
        if($action==='delete_user'){
            if($targetId===$uid){flash('حساب فعلی را نمی‌توانی حذف کنی.','error');redirect(url('users'));}
            $stored=[];$lastAdminBlocked=false;
            try{
                db_begin_write_transaction($db);$freshQ=$db->prepare('SELECT role,is_active FROM users WHERE id=?');$freshQ->execute([$targetId]);$freshTarget=$freshQ->fetch();if(!$freshTarget)throw new RuntimeException('user missing');
                if(($freshTarget['role']??'user')==='admin'&&!empty($freshTarget['is_active'])){$admins=(int)$db->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();if($admins<=1){$lastAdminBlocked=true;throw new RuntimeException('last admin');}}
                $q=$db->prepare('SELECT stored_name FROM user_files WHERE user_id=? UNION SELECT pf.stored_name FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE p.user_id=?');$q->execute([$targetId,$targetId]);foreach($q->fetchAll(PDO::FETCH_COLUMN) as$name){$name=(string)$name;if($name!==''&&basename($name)===$name)$stored[$name]=true;}
                $db->prepare('DELETE FROM users WHERE id=?')->execute([$targetId]);$db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash($lastAdminBlocked?'آخرین مدیر فعال را نمی‌توان حذف کرد.':'حذف کاربر انجام نشد و داده‌ها حفظ شدند.','error');redirect(url('users'));}
            $dir=ensure_upload_dir($config);$ref=$db->prepare('SELECT 1 FROM user_files WHERE stored_name=? UNION SELECT 1 FROM project_files WHERE stored_name=? LIMIT 1');
            foreach(array_keys($stored)as$name){$ref->execute([$name,$name]);if(!$ref->fetchColumn()){$path=$dir.DIRECTORY_SEPARATOR.$name;if(is_file($path))@unlink($path);}}
            flash('کاربر، داده‌ها و فایل‌های بدون مرجع متعلق به او حذف شدند.');redirect(url('users'));
        }
    }

    // v1.5.0 — module manager and no-code custom sections.
    if (in_array($action,['save_modules','save_custom_section','delete_custom_section'],true)) {
        if(!user_is_admin($db,$uid)){flash('فقط مدیر می‌تواند ساختار ماژول‌ها را تغییر دهد.','error');redirect(url('dashboard'));}
        if($action==='save_modules'){
            $defs=module_builtin_definitions();$rows=$_POST['module']??[];
            $stmt=$db->prepare('UPDATE module_settings SET title=?,icon=?,enabled=?,menu_visible=?,public_visible=?,searchable=?,admin_only=?,position=?,updated_at=? WHERE module_key=?');
            foreach($defs as$key=>$def){$r=is_array($rows[$key]??null)?$rows[$key]:[];$title=trim((string)($r['title']??$def['title']));$icon=trim((string)($r['icon']??$def['icon']));$position=(int)($r['position']??$def['position']);$stmt->execute([text_substr($title?:$def['title'],0,80),text_substr($icon?:$def['icon'],0,12),!empty($r['enabled'])?1:0,!empty($r['menu_visible'])?1:0,!empty($r['public_visible'])?1:0,!empty($r['searchable'])?1:0,!empty($r['admin_only'])?1:0,$position,now(),$key]);}
            flash('تنظیمات ماژول‌ها ذخیره شد.');redirect(url('modules'));
        }
        if($action==='save_custom_section'){
            $id=(int)($_POST['section_id']??0);$title=trim((string)($_POST['title']??''));$slug=custom_section_slug((string)($_POST['slug']??''));if($slug===''&&$title!=='')$slug='section-'.substr(sha1($title),0,8);
            if($title===''||$slug===''){flash('عنوان و شناسه بخش لازم است.','error');redirect(url('modules'));}
            $fields=custom_section_normalize_fields($_POST['field_key']??[],$_POST['field_label']??[],$_POST['field_type']??[],$_POST['field_options']??[]);$json=json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'[]';
            $vals=[text_substr($slug,0,80),text_substr($title,0,100),text_substr(trim((string)($_POST['icon']??'◆'))?:'◆',0,12),text_substr(trim((string)($_POST['description']??'')),0,1000),$json,!empty($_POST['enabled'])?1:0,!empty($_POST['menu_visible'])?1:0,!empty($_POST['public_visible'])?1:0,!empty($_POST['searchable'])?1:0,!empty($_POST['admin_only'])?1:0,(int)($_POST['position']??100),now()];
            try{if($id){$q=$db->prepare('UPDATE custom_sections SET slug=?,title=?,icon=?,description=?,fields_json=?,enabled=?,menu_visible=?,public_visible=?,searchable=?,admin_only=?,position=?,updated_at=? WHERE id=?');$q->execute([...$vals,$id]);}else{$q=$db->prepare('INSERT INTO custom_sections(slug,title,icon,description,fields_json,enabled,menu_visible,public_visible,searchable,admin_only,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([...array_slice($vals,0,11),now(),now()]);$id=(int)$db->lastInsertId();}flash('بخش سفارشی ذخیره شد.');}catch(Throwable $e){flash('شناسه این بخش تکراری یا نامعتبر است.','error');}
            redirect(url('modules',['edit'=>$id]));
        }
        if($action==='delete_custom_section'){$id=(int)($_POST['section_id']??0);$db->prepare('DELETE FROM custom_sections WHERE id=?')->execute([$id]);flash('بخش سفارشی و داده‌های آن حذف شد.');redirect(url('modules'));}
    }

    if(in_array($action,['save_custom_item','delete_custom_item'],true)){
        $sectionId=(int)($_POST['section_id']??0);$section=custom_section($db,$sectionId);
        if(!$section||!(int)$section['enabled']||((int)$section['admin_only']&&!user_is_admin($db,$uid))){flash('این بخش در دسترس نیست.','error');redirect(url('dashboard'));}
        if($action==='save_custom_item'){
            $itemId=(int)($_POST['item_id']??0);$title=text_substr(trim((string)($_POST['title']??''))?:'بدون عنوان',0,300);$data=[];
            foreach(custom_section_fields($section) as$f)$data[(string)$f['key']]=custom_section_value_from_post($db,$uid,$f,$_POST);
            $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'{}';$isPublic=!empty($section['public_visible'])&&!empty($_POST['is_public'])?1:0;$showHome=$isPublic&&!empty($_POST['show_on_home'])?1:0;
            if($itemId){$q=$db->prepare('UPDATE custom_section_items SET title=?,data_json=?,is_public=?,show_on_home=?,updated_at=? WHERE id=? AND section_id=? AND user_id=?');$q->execute([$title,$json,$isPublic,$showHome,now(),$itemId,$sectionId,$uid]);}else{$q=$db->prepare('INSERT INTO custom_section_items(section_id,user_id,title,data_json,is_archived,is_public,show_on_home,created_at,updated_at) VALUES(?,?,?,?,0,?,?,?,?)');$q->execute([$sectionId,$uid,$title,$json,$isPublic,$showHome,now(),now()]);}
            flash('مورد ذخیره شد.');redirect(url('custom-section',['id'=>$sectionId]));
        }
        $itemId=(int)($_POST['item_id']??0);$db->prepare('DELETE FROM custom_section_items WHERE id=? AND section_id=? AND user_id=?')->execute([$itemId,$sectionId,$uid]);flash('مورد حذف شد.');redirect(url('custom-section',['id'=>$sectionId]));
    }


    // v1.6.0 — Inbox, RBAC, updater and plugins.
    if($action==='save_inbox_item'){
        $title=text_substr(trim((string)($_POST['title']??'')),0,200);$body=text_substr(trim((string)($_POST['body']??'')),0,10000);$src=normalize_http_url((string)($_POST['source_url']??''));
        if($title===''&&$body===''&&$src===''){flash('چیزی برای ثبت وارد نشده است.','error');redirect(url('inbox'));}
        $db->prepare('INSERT INTO inbox_items(user_id,title,body,source_url,kind,status,created_at,updated_at) VALUES(?,?,?,?,\'text\',\'new\',?,?)')->execute([$uid,$title,$body,$src,now(),now()]);professional_log($db,$uid,'inbox.create','مورد جدید در صندوق ورودی ثبت شد.');flash('در صندوق ورودی ثبت شد.');redirect(url(isset($_POST['today_capture'])?'dashboard':'inbox'));
    }
    if($action==='archive_inbox_item'){$id=(int)($_POST['id']??0);$db->prepare("UPDATE inbox_items SET status='archived',updated_at=? WHERE id=? AND user_id=?")->execute([now(),$id,$uid]);redirect(url('inbox'));}
    if($action==='inbox_to_note'){
        $id=(int)($_POST['id']??0);$nid=0;
        try{
            db_begin_write_transaction($db);
            $q=$db->prepare("SELECT * FROM inbox_items WHERE id=? AND user_id=? AND status='new'");$q->execute([$id,$uid]);$r=$q->fetch();
            if(!$r){$db->rollBack();flash('این مورد قبلاً پردازش شده یا دیگر در دسترس نیست.','error');redirect(url('inbox'));}
            $title=trim((string)$r['title'])?:'یادداشت از Inbox';$body=e((string)$r['body']);if($r['source_url'])$body.='<p><a href="'.e($r['source_url']).'">'.e($r['source_url']).'</a></p>';
            $created=now();$db->prepare('INSERT INTO notes(user_id,title,body,category,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$title,$body,'Inbox',$created,$created]);$nid=(int)$db->lastInsertId();
            $fileId=(int)($r['file_id']??0);
            if($fileId>0){$fq=$db->prepare('SELECT id FROM user_files WHERE id=? AND user_id=?');$fq->execute([$fileId,$uid]);if($fq->fetchColumn())$db->prepare("INSERT OR IGNORE INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token,transcript) VALUES('note',?,?, 'inline',?,0,?,?, 'inherit',?,?)")->execute([$nid,$fileId,text_substr($title,0,500),$created,$created,bin2hex(random_bytes(24)),text_substr((string)$r['body'],0,20000)]);}
            $db->prepare("UPDATE inbox_items SET status='processed',updated_at=? WHERE id=? AND user_id=? AND status='new'")->execute([$created,$id,$uid]);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('تبدیل مورد Inbox انجام نشد و داده‌ها حفظ شدند.','error');redirect(url('inbox'));}
        flash('به یادداشت تبدیل شد و فایل پیوست نیز حفظ شد.');redirect(url('note',['id'=>$nid]));
    }
    if($action==='save_quick_voice'){
        $f=$_FILES['media_file']??null;if(!$f||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){http_response_code(400);echo json_encode(['ok'=>false,'error'=>'فایل صوتی دریافت نشد.'],JSON_UNESCAPED_UNICODE);exit;}
        $targetMode=(string)($_POST['target_mode']??'inbox');$targetPage=(string)($_POST['target_page']??'');$targetId=(int)($_POST['target_id']??0);$typeMap=['project'=>'project','template'=>'template','checklist'=>'checklist','note'=>'note'];$targetType=$typeMap[$targetPage]??'';$targetModule=controller_media_module($targetType);
        $quickAllowed=controller_module_allowed($db,$uid,'files','create')&&($targetMode==='context'?($targetId>0&&controller_module_allowed($db,$uid,$targetModule,'edit')&&media_entity_owner($db,$targetType,$targetId,$uid)):controller_module_allowed($db,$uid,'inbox','create'));
        if(!$quickAllowed){http_response_code(403);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>'نقش شما اجازه ثبت این فایل یا مقصد را ندارد.'],JSON_UNESCAPED_UNICODE);exit;}
        try{$tmp=(string)$f['tmp_name'];$size=(int)($f['size']??@filesize($tmp));if($size<1||$size>effective_library_upload_limit_bytes($config)||!is_uploaded_file($tmp))throw new RuntimeException('حجم یا منبع فایل صوتی معتبر نیست.');$name=safe_filename((string)$f['name']);$info=validate_managed_upload($tmp,$name);if(!str_starts_with((string)$info['mime'],'audio/'))throw new RuntimeException('فایل باید صوتی باشد.');$dir=ensure_upload_dir($config);$stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;if(!@move_uploaded_file($tmp,$dest))throw new RuntimeException('ذخیره فایل ناموفق بود.');@chmod($dest,0600);$title=text_substr(trim((string)($_POST['title']??'')),0,200);$trans=text_substr(trim((string)($_POST['transcript']??'')),0,20000);$db->beginTransaction();$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$name,$stored,(int)filesize($dest),$info['ext'],$info['mime'],$title,now(),now()]);$fid=(int)$db->lastInsertId();$targetMode=(string)($_POST['target_mode']??'inbox');$targetPage=(string)($_POST['target_page']??'');$targetId=(int)($_POST['target_id']??0);$typeMap=['project'=>'project','template'=>'template','checklist'=>'checklist','note'=>'note'];$attached=false;$redirect='';if($targetMode==='context'&&isset($typeMap[$targetPage])&&$targetId>0){$etype=$typeMap[$targetPage];if(media_entity_owner($db,$etype,$targetId,$uid)){$pq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM entity_media_links WHERE entity_type=? AND entity_id=?');$pq->execute([$etype,$targetId]);$db->prepare('INSERT INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token,transcript) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$etype,$targetId,$fid,'inline',$title,(int)$pq->fetchColumn(),now(),now(),'inherit',bin2hex(random_bytes(24)),$trans]);$attached=true;$redirect=media_entity_return($db,$etype,$targetId);}}if(!$attached){$db->prepare("INSERT INTO inbox_items(user_id,title,body,source_url,kind,file_id,status,created_at,updated_at) VALUES(?,?,?,'','voice',?,'new',?,?)")->execute([$uid,$title?:'ویس سریع',$trans,$fid,now(),now()]);$redirect=url('inbox');}$db->commit();header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true,'attached'=>$attached,'redirect'=>$redirect],JSON_UNESCAPED_UNICODE);exit;}catch(Throwable $e){if($db->inTransaction())$db->rollBack();if(isset($dest)&&is_file($dest))@unlink($dest);http_response_code(400);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);exit;}
    }
    if($action==='save_role_permissions'){
        if(!user_is_admin($db,$uid)){flash('دسترسی مدیر لازم است.','error');redirect(url('dashboard'));}$rid=(int)($_POST['role_id']??0);$rq=$db->prepare('SELECT role_key FROM roles WHERE id=?');$rq->execute([$rid]);$roleKey=(string)$rq->fetchColumn();if($roleKey===''||$roleKey==='admin'){flash($roleKey==='admin'?'نقش مدیر همیشه دسترسی کامل دارد و قابل محدودکردن نیست.':'نقش پیدا نشد.','error');redirect(url('settings',['tab'=>'access']));}$perm=is_array($_POST['perm']??null)?$_POST['perm']:[];$st=$db->prepare('INSERT INTO role_module_permissions(role_id,module_key,can_view,can_create,can_edit,can_delete,can_publish) VALUES(?,?,?,?,?,?,?) ON CONFLICT(role_id,module_key) DO UPDATE SET can_view=excluded.can_view,can_create=excluded.can_create,can_edit=excluded.can_edit,can_delete=excluded.can_delete,can_publish=excluded.can_publish');foreach(module_builtin_definitions() as$key=>$def){$r=is_array($perm[$key]??null)?$perm[$key]:[];$st->execute([$rid,$key,!empty($r['can_view'])?1:0,!empty($r['can_create'])?1:0,!empty($r['can_edit'])?1:0,!empty($r['can_delete'])?1:0,!empty($r['can_publish'])?1:0]);}flash('دسترسی نقش ذخیره شد.');redirect(url('settings',['tab'=>'access']));
    }
    if($action==='install_plugin'){
        if(!user_is_admin($db,$uid)){flash('دسترسی مدیر لازم است.','error');redirect(url('dashboard'));}$f=$_FILES['plugin_zip']??null;if(!$f||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('ZIP افزونه دریافت نشد.','error');redirect(url('plugins'));}[$ok,$msg]=advanced_install_plugin($db,(string)$f['tmp_name'],(string)$f['name']);flash($msg,$ok?'success':'error');redirect(url('plugins'));
    }
    if($action==='toggle_plugin'){
        if(!user_is_admin($db,$uid)){redirect(url('dashboard'));}$key=(string)($_POST['plugin_key']??'');$q=$db->prepare('SELECT enabled FROM plugin_registry WHERE plugin_key=?');$q->execute([$key]);$v=$q->fetchColumn();if($v!==false)$db->prepare('UPDATE plugin_registry SET enabled=?,updated_at=? WHERE plugin_key=?')->execute([(int)$v?0:1,now(),$key]);flash('وضعیت افزونه تغییر کرد.');redirect(url('plugins'));
    }
    if($action==='delete_plugin'){
        if(!user_is_admin($db,$uid)){redirect(url('dashboard'));}$key=strtolower(trim((string)($_POST['plugin_key']??'')));if(preg_match('/^[a-z][a-z0-9_-]{1,63}$/',$key)){$db->prepare('DELETE FROM plugin_registry WHERE plugin_key=?')->execute([$key]);advanced_remove_tree(advanced_plugin_dir().DIRECTORY_SEPARATOR.$key);flash('افزونه حذف شد.');}redirect(url('plugins'));
    }

    if($action==='check_github_update'){
        if(!user_is_admin($db,$uid)){redirect(url('dashboard'));}$repo=trim((string)($_POST['github_repo']??''));advanced_meta_set($db,'github_repo',$repo);[$ok,$msg,$data]=advanced_github_latest($repo);if($ok){$_SESSION['mininote_latest_release']=$data;flash('آخرین Release دریافت شد.');}else{unset($_SESSION['mininote_latest_release']);flash($msg,'error');}redirect(url('settings',['tab'=>'update']));
    }
    if($action==='install_github_update'){
        if(!user_is_admin($db,$uid)){redirect(url('dashboard'));}$rel=$_SESSION['mininote_latest_release']??null;if(!is_array($rel)||empty($rel['asset_url'])){flash('Release معتبر برای نصب وجود ندارد.','error');redirect(url('settings',['tab'=>'update']));}$tmp=tempnam(sys_get_temp_dir(),'mininote-gh-');[$ok,$msg]=advanced_download_github_asset((string)$rel['asset_url'],$tmp);if($ok){[$ok,$msg]=advanced_install_update($db,$config,$tmp,(string)($rel['asset_name']??'github-release.zip'));}@unlink($tmp);flash($msg,$ok?'success':'error');redirect(url('settings',['tab'=>'update']));
    }
    if($action==='rollback_code'){
        if(!user_is_admin($db,$uid)){redirect(url('dashboard'));}$lock=(string)$config['data_path'].DIRECTORY_SEPARATOR.'upgrade.lock';if(is_file($lock)&&time()-(int)@filemtime($lock)>=1800)@unlink($lock);$lh=@fopen($lock,'x');if(!$lh){flash('یک عملیات بروزرسانی یا Rollback دیگر در حال اجراست.','error');redirect(url('settings',['tab'=>'update']));}fwrite($lh,(string)getmypid());fclose($lh);try{[$ok,$msg]=advanced_restore_code_rollback($config,(string)($_POST['rollback_name']??''));}finally{@unlink($lock);}flash($msg,$ok?'success':'error');redirect(url('settings',['tab'=>'update']));
    }

    if($action==='install_update_zip'){
        if(!user_is_admin($db,$uid)){flash('دسترسی مدیر لازم است.','error');redirect(url('dashboard'));}$f=$_FILES['update_zip']??null;if(!$f||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('ZIP بروزرسانی دریافت نشد.','error');redirect(url('settings',['tab'=>'update']));}[$ok,$msg]=advanced_install_update($db,$config,(string)$f['tmp_name'],safe_filename((string)$f['name']));flash($msg,$ok?'success':'error');redirect(url('settings',['tab'=>'update']));
    }

    switch ($action) {
        case 'attach_entity_media':
            $type=trim((string)($_POST['entity_type']??''));$eid=(int)($_POST['entity_id']??0);$fid=(int)($_POST['file_id']??0);$mode=(string)($_POST['display_mode']??'auto');$caption=text_substr(trim((string)($_POST['caption']??'')),0,500);$transcript=text_substr(trim((string)($_POST['transcript']??'')),0,20000);if(!in_array($mode,['auto','inline','attachment'],true))$mode='auto';$scope=(string)($_POST['access_scope']??'inherit');if(!in_array($scope,['inherit','private','share','public'],true))$scope='inherit';
            if(!controller_module_allowed($db,$uid,controller_media_module($type),'edit')||!controller_module_allowed($db,$uid,'files','view')){flash('نقش شما اجازه اتصال فایل را ندارد.','error');redirect(url('dashboard'));}
            if(media_entity_owner($db,$type,$eid,$uid)){$q=$db->prepare('SELECT id FROM user_files WHERE id=? AND user_id=?');$q->execute([$fid,$uid]);if($q->fetchColumn()){$pq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM entity_media_links WHERE entity_type=? AND entity_id=?');$pq->execute([$type,$eid]);$db->prepare('INSERT OR REPLACE INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token,transcript) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$type,$eid,$fid,$mode,$caption,(int)$pq->fetchColumn(),now(),now(),$scope,bin2hex(random_bytes(24)),$transcript]);flash('فایل متصل شد.');}}redirect(media_entity_return($db,$type,$eid));
        case 'upload_entity_media':
            $type=trim((string)($_POST['entity_type']??''));$eid=(int)($_POST['entity_id']??0);$mode=(string)($_POST['display_mode']??'auto');$caption=text_substr(trim((string)($_POST['caption']??'')),0,500);$transcript=text_substr(trim((string)($_POST['transcript']??'')),0,20000);if(!in_array($mode,['auto','inline','attachment'],true))$mode='auto';$scope=(string)($_POST['access_scope']??'inherit');if(!in_array($scope,['inherit','private','share','public'],true))$scope='inherit';if(!media_entity_owner($db,$type,$eid,$uid)){flash('مقصد نامعتبر است.','error');redirect(url('dashboard'));}$f=$_FILES['media_file']??null;if(!$f||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('آپلود انجام نشد.','error');redirect(media_entity_return($db,$type,$eid));}
            if(!controller_module_allowed($db,$uid,controller_media_module($type),'edit')||!controller_module_allowed($db,$uid,'files','create')){flash('نقش شما اجازه آپلود در این بخش را ندارد.','error');redirect(url('dashboard'));}
            try{$tmp=(string)$f['tmp_name'];$size=(int)($f['size']??@filesize($tmp));if($size<1||$size>effective_library_upload_limit_bytes($config)||!is_uploaded_file($tmp))throw new RuntimeException('حجم یا منبع فایل معتبر نیست.');$name=safe_filename((string)$f['name']);$info=validate_managed_upload($tmp,$name);$name=(string)$info['name'];$dir=ensure_upload_dir($config);$stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;if(!@move_uploaded_file($tmp,$dest))throw new RuntimeException('انتقال فایل ناموفق بود.');@chmod($dest,0600);$db->beginTransaction();$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$name,$stored,(int)filesize($dest),$info['ext'],$info['mime'],$caption,now(),now()]);$fid=(int)$db->lastInsertId();$pq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM entity_media_links WHERE entity_type=? AND entity_id=?');$pq->execute([$type,$eid]);$db->prepare('INSERT INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token,transcript) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$type,$eid,$fid,$mode,$caption,(int)$pq->fetchColumn(),now(),now(),$scope,bin2hex(random_bytes(24)),$transcript]);$db->commit();flash('فایل آپلود و متصل شد.');}catch(Throwable $e){if($db->inTransaction())$db->rollBack();if(isset($dest)&&is_file($dest))@unlink($dest);flash('آپلود ناموفق بود: '.$e->getMessage(),'error');}redirect(media_entity_return($db,$type,$eid));
        case 'detach_entity_media':
            $mid=(int)($_POST['media_id']??0);$q=$db->prepare('SELECT * FROM entity_media_links WHERE id=?');$q->execute([$mid]);$m=$q->fetch();if($m&&controller_module_allowed($db,$uid,controller_media_module((string)$m['entity_type']),'edit')&&media_entity_owner($db,(string)$m['entity_type'],(int)$m['entity_id'],$uid)){$db->prepare('DELETE FROM entity_media_links WHERE id=?')->execute([$mid]);flash('پیوست جدا شد؛ فایل اصلی در فایل‌های من باقی ماند.');redirect(media_entity_return($db,(string)$m['entity_type'],(int)$m['entity_id']));}redirect(url('dashboard'));
        case 'save_note_category':
            $cid=(int)($_POST['category_id']??0);$name=normalize_content_category((string)($_POST['name']??''));
            if($name===''){flash('نام دسته‌بندی را وارد کن.','error');redirect(url('notes'));}
            try{if($cid){$q=$db->prepare('SELECT * FROM note_categories WHERE id=? AND user_id=?');$q->execute([$cid,$uid]);$old=$q->fetch();if($old){$db->prepare('UPDATE note_categories SET name=?,updated_at=? WHERE id=? AND user_id=?')->execute([$name,now(),$cid,$uid]);$db->prepare('UPDATE notes SET category=? WHERE user_id=? AND category=?')->execute([$name,$uid,$old['name']]);}}else{$pos=(int)$db->query('SELECT COALESCE(MAX(position),-1)+1 FROM note_categories WHERE user_id='.(int)$uid)->fetchColumn();$db->prepare('INSERT INTO note_categories(user_id,name,position,is_archived,created_at,updated_at) VALUES(?,?,?,0,?,?)')->execute([$uid,$name,$pos,now(),now()]);}flash('دسته‌بندی ذخیره شد.');}catch(Throwable $e){flash('این نام دسته‌بندی قبلاً وجود دارد.','error');}
            redirect(url('notes'));

        case 'archive_note_category':
            $cid=(int)($_POST['category_id']??0);$db->prepare('UPDATE note_categories SET is_archived=1,updated_at=? WHERE id=? AND user_id=?')->execute([now(),$cid,$uid]);flash('دسته‌بندی آرشیو شد.');redirect(url('notes'));

        case 'attach_note_media':
            $noteId=(int)($_POST['note_id']??0);if(!owned_row($db,'notes',$noteId,$uid)){flash('یادداشت پیدا نشد.','error');redirect(url('notes'));}
            $fileId=(int)($_POST['user_file_id']??0);$manual=trim((string)($_POST['public_filename']??''));$caption=trim((string)($_POST['caption']??''));$media='file';
            if($fileId){$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$fileId,$uid]);$f=$q->fetch();if(!$f){flash('فایل پیدا نشد.','error');redirect(url('note',['id'=>$noteId]));}$ext=strtolower((string)$f['file_ext']);}
            else{$all=public_manual_files($config);$match=null;foreach($all as $mf)if(($mf['relative']??'')===$manual){$match=$mf;break;}if(!$match){flash('فایل عمومی پیدا نشد.','error');redirect(url('note',['id'=>$noteId]));}$ext=(string)$match['ext'];}
            if(in_array($ext,['jpg','jpeg','png','webp','gif','svg'],true))$media='image';elseif(in_array($ext,['mp3','wav','m4a','ogg','aac','flac'],true))$media='audio';elseif(in_array($ext,['mp4','webm','mov','m4v'],true))$media='video';
            $posq=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM note_media WHERE note_id=?');$posq->execute([$noteId]);$db->prepare('INSERT INTO note_media(note_id,user_file_id,public_filename,media_type,caption,position,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$noteId,$fileId?:null,$fileId?'':$manual,$media,$caption,(int)$posq->fetchColumn(),now()]);flash('رسانه به یادداشت اضافه شد.');redirect(url('note',['id'=>$noteId]));

        case 'detach_note_media':
            $mid=(int)($_POST['media_id']??0);$q=$db->prepare('SELECT nm.note_id,n.user_id FROM note_media nm JOIN notes n ON n.id=nm.note_id WHERE nm.id=?');$q->execute([$mid]);$m=$q->fetch();if($m&&(int)$m['user_id']===$uid)$db->prepare('DELETE FROM note_media WHERE id=?')->execute([$mid]);else flash('رسانه پیدا نشد.','error');redirect(url('note',['id'=>$m['note_id']??0]));

        case 'save_note':
            $id = max(0,(int)($_POST['id'] ?? 0));
            $back=url('note',$id?['id'=>$id]:[]);
            if($id&&!owned_row($db,'notes',$id,$uid)){flash('یادداشت برای ویرایش پیدا نشد.','error');redirect(url('notes'));}
            $readNote=static fn(string $k): string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
            $title=trim($readNote('title'))?:'یادداشت بدون عنوان';
            $body=sanitize_note_html($readNote('body'));
            $category=normalize_content_category($readNote('category')?:'عمومی');
            $editable=$readNote('note_html_mode')==='editable';
            $remove=$readNote('note_html_remove')==='1';
            $upload=null;$existing=$id;
            try{
                if(isset($_FILES['note_html'])&&($_FILES['note_html']['error']??null)!==UPLOAD_ERR_NO_FILE){
                    $upload=note_html_upload($_FILES['note_html'],$config,$editable);
                    if($editable)$body.=($body!==''?'<br><br>':'').$upload[1];
                }
                db_begin_write_transaction($db);
                if($id){
                    if(!owned_row($db,'notes',$id,$uid))throw new InvalidArgumentException('یادداشت برای ویرایش پیدا نشد.');
                    if(isset($_POST['note_revision'])&&!hash_equals(note_edit_revision($db,owned_row($db,'notes',$id,$uid)),$readNote('note_revision')))
                        throw new InvalidArgumentException('یادداشت در صفحهٔ دیگری تغییر کرده است. متن خود را از پیش‌نویس بازیابی کنید.');
                    professional_snapshot_entity($db,$uid,'note',$id);
                    $db->prepare('UPDATE notes SET title=?,body=?,category=?,updated_at=? WHERE id=? AND user_id=?')->execute([$title,$body,$category,now(),$id,$uid]);
                }else{
                    $db->prepare('INSERT INTO notes(user_id,title,body,category,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$uid,$title,$body,$category,now(),now()]);
                    $id=(int)$db->lastInsertId();
                }
                if($upload&&!$editable){
                    $size=$db->prepare('SELECT COALESCE(SUM(length(CAST(d.markup AS BLOB))),0) FROM note_html_documents d JOIN notes n ON n.id=d.note_id WHERE n.user_id=? AND d.note_id<>?');
                    $size->execute([$uid,$id]);
                    if((int)$size->fetchColumn()+strlen($upload[1])>67108864)throw new InvalidArgumentException('سقف فضای HTML یادداشت‌ها (۶۴ مگابایت) پر شده است.');
                    $db->prepare('INSERT INTO note_html_documents(note_id,filename,markup,updated_at) VALUES(?,?,?,?) ON CONFLICT(note_id) DO UPDATE SET filename=excluded.filename,markup=excluded.markup,updated_at=excluded.updated_at')->execute([$id,$upload[0],$upload[1],now()]);
                }elseif($remove)$db->prepare('DELETE FROM note_html_documents WHERE note_id=?')->execute([$id]);
                if(isset($_POST['editor_placement'])&&module_user_can($db,$uid,'notes','publish')){
                    $placement=work_editor_placement_input($_POST);
                    if(!$existing&&$placement['status']==='private'){
                        $db->prepare("INSERT INTO public_listings(user_id,entity_type,entity_id,public_slug,is_public,private_override,show_on_home,allow_feedback,created_at,updated_at) VALUES(?,'note',?,?,0,1,0,0,?,?)")->execute([$uid,$id,public_unique_slug($db,'note','note-'.$id,'',$id),now(),now()]);
                    }
                    if($placement['status']!==''&&($placement['status']!=='private'||$existing))work_save_publication($db,$uid,'note',$id,['title'=>$title],$placement);
                }
                $db->commit();
                unset($_SESSION['note_retry'][$uid][$existing]);
                flash($upload?'فایل HTML وارد و یادداشت ذخیره شد.':($existing?'یادداشت ذخیره شد.':'یادداشت ساخته شد.'));
            }catch(InvalidArgumentException $e){
                if($db->inTransaction())$db->rollBack();
                if(strlen($body)<500000)$_SESSION['note_retry'][$uid]=[$existing=>[$title,$body]];
                flash($e->getMessage().' یادداشت در این درخواست تغییر نکرد.','error');redirect($back);
            }catch(Throwable $e){
                if($db->inTransaction())$db->rollBack();
                mininote_log_event($config,'error','Note save failed',['type'=>get_class($e),'detail'=>$e->getMessage()]);
                flash('ذخیرهٔ یادداشت انجام نشد.','error');redirect($back);
            }
            redirect(url('note',['id'=>$id]));

        case 'toggle_note_pin':
            $id = (int)($_POST['id'] ?? 0);
            if ($row = owned_row($db,'notes',$id,$uid)) {
                $db->prepare('UPDATE notes SET is_pinned=?,updated_at=? WHERE id=?')->execute([$row['is_pinned']?0:1,now(),$id]);
            } else { flash('یادداشت پیدا نشد.','error'); }
            redirect(url('notes'));

        case 'archive_note':
            $id = (int)($_POST['id'] ?? 0);
            if ($row = owned_row($db,'notes',$id,$uid)) {
                $db->prepare('UPDATE notes SET is_archived=?,updated_at=? WHERE id=?')->execute([$row['is_archived']?0:1,now(),$id]);
            } else { flash('یادداشت پیدا نشد.','error'); }
            redirect(url('notes'));

        case 'delete_note':
            $id=(int)($_POST['id']??0);if(professional_trash_entity($db,$uid,'note',$id))flash('یادداشت به سطل زباله منتقل شد.');else flash('انتقال یادداشت به سطل زباله انجام نشد؛ داده‌ها حفظ شدند.','error');redirect(url('notes'));

        case 'save_checklist':
            $id = (int)($_POST['id'] ?? 0);
            if($id>0&&!owned_row($db,'checklists',$id,$uid)){flash('چک‌لیست برای ویرایش پیدا نشد.','error');redirect(url('checklists'));}
            $title = trim((string)($_POST['title'] ?? '')) ?: 'چک‌لیست بدون عنوان';
            $description = trim((string)($_POST['description'] ?? ''));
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
            $listId=(int)($_POST['checklist_id']??0);$parentId=max(0,(int)($_POST['parent_item_id']??0));
            try{checklist_add_item($db,$uid,$listId,$parentId,$_POST);}
            catch(Throwable $e){
                if(!($e instanceof InvalidArgumentException))mininote_log_event($config,'error','Checklist add failed',['detail'=>$e->getMessage()]);
                flash($e instanceof InvalidArgumentException?$e->getMessage():'افزودن مورد انجام نشد؛ داده‌های قبلی حفظ شدند.','error');
            }
            redirect(url('checklist',['id'=>$listId]));

        case 'import_checklist_text':
            $listId = max(0, (int)($_POST['checklist_id'] ?? 0));
            $return = url('checklist',['id'=>$listId]);
            if (!owned_row($db,'checklists',$listId,$uid)) {flash('چک‌لیست پیدا نشد.','error');redirect(url('checklists'));}
            $file = $_FILES['text_file'] ?? null;
            try {
                if (is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? '')) ||
                        (int)($file['size'] ?? 0) < 1 || (int)$file['size'] > 262144 ||
                        !preg_match('/\.txt$/i', (string)($file['name'] ?? ''))) {
                        throw new InvalidArgumentException('فایل .txt معتبر با حجم حداکثر ۲۵۶ کیلوبایت انتخاب کن.');
                    }
                    $text = file_get_contents((string)$file['tmp_name']);
                    if ($text === false) throw new RuntimeException('خواندن فایل ناموفق بود.');
                } else {
                    $text = (string)($_POST['import_text'] ?? '');
                }
                $items = parse_checklist_text($text);
                import_checklist_text($db,$uid,$listId,$items);
                flash(fa_digits(count($items)).' مورد به چک‌لیست افزوده شد.');
            } catch (InvalidArgumentException $e) {
                flash($e->getMessage(),'error');
            } catch (Throwable $e) {
                mininote_log_event($config,'error','Checklist text import failed',['detail'=>$e->getMessage()]);
                flash('ورود موارد انجام نشد؛ هیچ موردی از این فایل ذخیره نشد. کد پیگیری: '.mininote_request_id(),'error');
            }
            redirect($return);

        case 'toggle_checklist_item':
            $itemId=(int)($_POST['item_id']??0);$listId=0;
            try{
                db_begin_write_transaction($db);
                $q=$db->prepare('SELECT ci.*,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?');$q->execute([$itemId,$uid]);$item=$q->fetch();
                if(!$item)throw new InvalidArgumentException('مورد چک‌لیست پیدا نشد.');
                $listId=(int)$item['checklist_id'];professional_snapshot_entity($db,$uid,'checklist',$listId);
                $done=!$item['is_done'];$ts=now();
                $db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done?1:0,$done?$ts:null,$ts,$itemId]);
                recalc_checklist_item_completion($db,$itemId);sync_checklist_completion($db,$listId);sync_checklist_item_to_project_items($db,$itemId);
                $db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('تغییر وضعیت ذخیره نشد.','error');}
            redirect($listId?url('checklist',['id'=>$listId]):url('checklists'));

        case 'edit_checklist_item':
            $itemId=(int)($_POST['item_id']??0);
            $stmt=$db->prepare('SELECT ci.checklist_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?');$stmt->execute([$itemId,$uid]);$listId=(int)$stmt->fetchColumn();
            try{checklist_update_item($db,$uid,$itemId,$_POST);flash('مورد چک‌لیست ذخیره شد.');}
            catch(Throwable $e){flash($e instanceof InvalidArgumentException||$e->getCode()===409?$e->getMessage():'ویرایش ذخیره نشد؛ داده‌های قبلی حفظ شدند.','error');}
            redirect($listId?url('checklist',['id'=>$listId]):url('checklists'));

        case 'delete_checklist_item':
            $itemId=(int)($_POST['item_id']??0);
            $stmt=$db->prepare('SELECT ci.checklist_id,ci.parent_item_id,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=?');
            $stmt->execute([$itemId]); $item=$stmt->fetch();
            if ($item && (int)$item['user_id']===$uid) {
                try{db_begin_write_transaction($db);if(!delete_scoped_tree_rows($db,'checklist',$itemId,(int)$item['checklist_id']))throw new RuntimeException('tree delete failed');$parent=(int)($item['parent_item_id']??0);if($parent)recalc_checklist_item_completion($db,$parent,true,(int)$item['checklist_id']);sync_checklist_completion($db,(int)$item['checklist_id']);sync_checklist_applications($db,(int)$item['checklist_id']);$db->commit();}
                catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('حذف مورد انجام نشد و داده‌ها حفظ شدند.','error');}
            }
            redirect(url('checklist',['id'=>$item['checklist_id'] ?? 0]));

        case 'archive_checklist':
            $id=(int)($_POST['id']??0); if($r=owned_row($db,'checklists',$id,$uid)) $db->prepare('UPDATE checklists SET is_archived=?,updated_at=? WHERE id=?')->execute([$r['is_archived']?0:1,now(),$id]); else flash('چک‌لیست پیدا نشد.','error');
            redirect(url('checklists'));

        case 'delete_checklist':
            $id=(int)($_POST['id']??0);if(professional_trash_entity($db,$uid,'checklist',$id))flash('چک‌لیست به سطل زباله منتقل شد.');else flash('انتقال چک‌لیست به سطل زباله انجام نشد؛ داده‌ها حفظ شدند.','error');redirect(url('checklists'));

        case 'save_project':
            $id=(int)($_POST['id']??0);
            if($id>0&&!owned_row($db,'projects',$id,$uid)){flash('پروژه برای ویرایش پیدا نشد.','error');redirect(url('projects'));}
            $title=trim((string)($_POST['title']??'')) ?: 'پروژه بدون عنوان';
            $desc=trim((string)($_POST['description']??''));
            $category=normalize_content_category($_POST['category']??'عمومی');
            $status=$_POST['status']??'active';
            $priority=$_POST['priority']??'normal';
            $projectType=$_POST['project_type']??'other';
            $projectUrl=normalize_http_url($_POST['project_url']??'');
            $adminUrl=normalize_http_url($_POST['admin_url']??'');
            $repoUrl=normalize_http_url($_POST['repository_url']??'');
            $currentVersion=trim((string)($_POST['current_version']??''));
            $techStack=trim((string)($_POST['tech_stack']??''));
            $clientName=trim((string)($_POST['client_name']??''));
            $tags=trim((string)($_POST['tags']??''));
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
            try{
                db_begin_write_transaction($db);
                $s=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stages WHERE project_id=? AND COALESCE(parent_stage_id,0)=?');$s->execute([$projectId,$parentStageId]);$pos=(int)$s->fetchColumn();
            $db->prepare('INSERT INTO project_stages(project_id,parent_stage_id,title,description,link_url,weight,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$projectId,$parentStageId?:null,$title,$desc,$linkUrl,$weight,$pos,now(),now()]);
            $stageId=(int)$db->lastInsertId();
            if($sourceType==='template' && $sourceRow){$db->prepare('INSERT OR REPLACE INTO project_stage_template_links(project_id,stage_id,template_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$projectId,$stageId,$sourceId,now(),now()]);$q=$db->prepare('SELECT * FROM workflow_template_stages WHERE template_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$q->execute([$sourceId]);$ins=$db->prepare('INSERT INTO project_stage_template_items(project_id,stage_id,template_id,template_stage_id,parent_template_stage_id,title,description,link_url,position,is_done,completed_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');foreach($q as$it){$done=!empty($it['is_done'])?1:0;$ins->execute([$projectId,$stageId,$sourceId,(int)$it['id'],(int)($it['parent_stage_id']??0)?:null,$it['title'],$it['description']??'',$it['link_url']??'',(int)$it['position'],$done,$done?($it['completed_at']??now()):null,now(),now()]);}}
            if($sourceType==='checklist' && $sourceRow){$db->prepare('INSERT OR REPLACE INTO project_stage_checklist_links(project_id,stage_id,checklist_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$projectId,$stageId,$sourceId,now(),now()]);ensure_project_stage_checklist_sync($db,$stageId);}
            $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]);
                recalc_project_stage_completion($db,$stageId);if($parentStageId)recalc_project_stage_completion($db,$parentStageId);
                $db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('افزودن مرحله انجام نشد و داده‌ها حفظ شدند.','error');redirect(url('project',['id'=>$projectId]));}
            flash($sourceType==='manual'?'مرحله اضافه شد.':($sourceType==='template'?'مرحله همراه زیرمرحله‌های قالب اضافه شد.':'مرحله همراه موارد چک‌لیست اضافه شد.'));
            redirect(url('project',['id'=>$projectId]));

        case 'toggle_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$projectId=0;
            try{
                db_begin_write_transaction($db);
                $q=$db->prepare('SELECT ps.*,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=? AND p.user_id=?');$q->execute([$stageId,$uid]);$stage=$q->fetch();
                if(!$stage)throw new InvalidArgumentException('مرحله پیدا نشد.');
                $projectId=(int)$stage['project_id'];$done=empty($stage['is_done']);
                if($done&&professional_stage_blocked($db,$stageId))throw new InvalidArgumentException('ابتدا پیش‌نیازهای این مرحله را تکمیل کن.');
                professional_snapshot_entity($db,$uid,'project',$projectId);
                $ts=now();$db->prepare('UPDATE project_stages SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done?1:0,$done?$ts:null,$ts,$stageId]);
                recalc_project_stage_completion($db,$stageId);
                $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([$ts,$projectId]);$db->commit();
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash($e instanceof InvalidArgumentException?$e->getMessage():'تغییر وضعیت مرحله ذخیره نشد.','error');}
            redirect($projectId?url('project',['id'=>$projectId]):url('projects'));

        case 'edit_project_stage':
            $stageId=(int)($_POST['stage_id']??0); $title=trim((string)($_POST['title']??'')); $desc=trim((string)($_POST['description']??'')); $linkUrl=normalize_http_url($_POST['link_url']??''); $weight=max(0.1,min(100,(float)($_POST['weight']??1))); $reminderAt=normalize_reminder_at((string)($_POST['reminder_date']??''),(string)($_POST['reminder_time']??''));
            $s=$db->prepare('SELECT ps.project_id,ps.parent_stage_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid && $title!=='') $db->prepare('UPDATE project_stages SET title=?,description=?,link_url=?,weight=?,reminder_at=?,updated_at=? WHERE id=?')->execute([$title,$desc,$linkUrl,$weight,$reminderAt,now(),$stageId]);
            else flash('مرحله معتبر نیست یا عنوان خالی است.','error');
            redirect(url('project',['id'=>$stage['project_id'] ?? 0]));

        case 'delete_project_stage':
            $stageId=(int)($_POST['stage_id']??0);
            $s=$db->prepare('SELECT ps.project_id,ps.parent_stage_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid){try{db_begin_write_transaction($db);if(!delete_scoped_tree_rows($db,'project',$stageId,(int)$stage['project_id']))throw new RuntimeException('tree delete failed');$parent=(int)($stage['parent_stage_id']??0);if($parent)recalc_project_stage_completion($db,$parent,true,(int)$stage['project_id']);$db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),(int)$stage['project_id']]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('حذف مرحله انجام نشد و داده‌ها حفظ شدند.','error');}}else{flash('مرحله پیدا نشد.','error');}
            redirect(url('project',['id'=>$stage['project_id'] ?? 0]));

        case 'link_note_to_project_stage':
            $projectId=(int)($_POST['project_id']??0);$stageId=(int)($_POST['stage_id']??0);$noteId=(int)($_POST['note_id']??0);$showPublic=!empty($_POST['show_public'])?1:0;
            $linked=false;
            if(owned_row($db,'projects',$projectId,$uid) && owned_row($db,'notes',$noteId,$uid)){$q=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$q->execute([$stageId,$projectId]);if($q->fetchColumn()){$posQ=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stage_note_links WHERE stage_id=?');$posQ->execute([$stageId]);$db->prepare('INSERT OR REPLACE INTO project_stage_note_links(project_id,stage_id,note_id,show_public,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$projectId,$stageId,$noteId,$showPublic,(int)$posQ->fetchColumn(),now(),now()]);$linked=true;}}
            if(!$linked)flash('یادداشت به مرحله متصل نشد.','error');
            redirect(url('project',['id'=>$projectId]));

        case 'create_note_for_project_stage':
            $projectId=(int)($_POST['project_id']??0);$stageId=(int)($_POST['stage_id']??0);$title=trim((string)($_POST['title']??''));$body=sanitize_note_html((string)($_POST['body']??''));$showPublic=!empty($_POST['show_public'])?1:0;
            $created=false;
            if($title!=='' && owned_row($db,'projects',$projectId,$uid)){$q=$db->prepare('SELECT 1 FROM project_stages WHERE id=? AND project_id=?');$q->execute([$stageId,$projectId]);if($q->fetchColumn()){$db->prepare('INSERT INTO notes(user_id,title,body,category,is_pinned,is_archived,created_at,updated_at) VALUES(?,?,?,?,0,0,?,?)')->execute([$uid,$title,$body,'عمومی',now(),now()]);$noteId=(int)$db->lastInsertId();$posQ=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stage_note_links WHERE stage_id=?');$posQ->execute([$stageId]);$db->prepare('INSERT INTO project_stage_note_links(project_id,stage_id,note_id,show_public,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$projectId,$stageId,$noteId,$showPublic,(int)$posQ->fetchColumn(),now(),now()]);$created=true;}}
            if(!$created)flash('ساخت یادداشت برای مرحله انجام نشد.','error');
            redirect(url('project',['id'=>$projectId]));

        case 'unlink_note_from_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$noteId=(int)($_POST['note_id']??0);$q=$db->prepare('SELECT ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$sr=$q->fetch();if($sr&&(int)$sr['user_id']===$uid)$db->prepare('DELETE FROM project_stage_note_links WHERE stage_id=? AND note_id=?')->execute([$stageId,$noteId]);else flash('یادداشت از مرحله جدا نشد.','error');redirect(url('project',['id'=>(int)($sr['project_id']??0)]));

        case 'toggle_project_stage_note_public':
            $stageId=(int)($_POST['stage_id']??0);$noteId=(int)($_POST['note_id']??0);$q=$db->prepare('SELECT ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$sr=$q->fetch();if($sr&&(int)$sr['user_id']===$uid)$db->prepare('UPDATE project_stage_note_links SET show_public=CASE WHEN show_public=1 THEN 0 ELSE 1 END,updated_at=? WHERE stage_id=? AND note_id=?')->execute([now(),$stageId,$noteId]);else flash('تغییر وضعیت انتشار یادداشت مرحله انجام نشد.','error');redirect(url('project',['id'=>(int)($sr['project_id']??0)]));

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
            $id=(int)($_POST['id']??0); if($r=owned_row($db,'projects',$id,$uid)) $db->prepare('UPDATE projects SET is_archived=?,updated_at=? WHERE id=?')->execute([$r['is_archived']?0:1,now(),$id]); else flash('پروژه پیدا نشد.','error');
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
            $version=trim((string)($_POST['version_label']??''));
            $note=trim((string)($_POST['file_note']??''));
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
            $file=$_FILES['library_file']??null;$effectiveMax=effective_library_upload_limit_bytes($config);
            if(!$file || (int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('آپلود فایل انجام نشد: '.upload_error_message((int)($file['error']??UPLOAD_ERR_NO_FILE)),'error');redirect(url('files'));}
            $original=safe_filename((string)$file['name']);$size=(int)($file['size']??0);if($size<=0||$size>$effectiveMax){flash('حجم فایل معتبر نیست یا از سقف مجاز بیشتر است.','error');redirect(url('files'));}
            if(!is_uploaded_file((string)$file['tmp_name'])){flash('فایل موقت آپلود معتبر نیست.','error');redirect(url('files'));}
            try{$info=validate_managed_upload((string)$file['tmp_name'],$original);$dir=ensure_upload_dir($config);}catch(Throwable $e){flash($e->getMessage(),'error');redirect(url('files'));}
            $stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;if(!@move_uploaded_file((string)$file['tmp_name'],$dest)){flash('انتقال فایل به فضای امن ناموفق بود.','error');redirect(url('files'));}@chmod($dest,0600);
            try{$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$original,$stored,$size,$info['ext'],$info['mime'],trim((string)($_POST['file_note']??'')),now(),now()]);}catch(Throwable $e){@unlink($dest);flash('ثبت فایل در دیتابیس ناموفق بود.','error');redirect(url('files'));}
            flash('فایل به «فایل‌های من» اضافه شد.');redirect(url('files'));

        case 'delete_library_file':
            $fileId=(int)($_POST['file_id']??0);$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$fileId,$uid]);$uf=$q->fetch();
            if($uf){$path=managed_upload_path($config,(string)($uf['stored_name']??''),false);try{if($path===null)throw new RuntimeException('invalid stored filename');storage_transactional_file_delete($db,$config,$path,function()use($db,$fileId,$uid){$db->prepare('DELETE FROM user_files WHERE id=? AND user_id=?')->execute([$fileId,$uid]);});flash('فایل حذف شد.');}catch(Throwable $e){flash('حذف امن فایل انجام نشد؛ فایل و رکورد حفظ شدند.','error');}}
            redirect(url('files'));


        case 'save_project_comment_settings':
            $projectId=(int)($_POST['project_id']??0);if(owned_row($db,'projects',$projectId,$uid)){$db->prepare('UPDATE projects SET allow_stage_comments=?,updated_at=? WHERE id=?')->execute([!empty($_POST['allow_stage_comments'])?1:0,now(),$projectId]);flash('تنظیمات کامنت مراحل ذخیره شد.');}else{flash('پروژه پیدا نشد.','error');}redirect(url('project',['id'=>$projectId]));

        case 'stage_comment_status':
            $cid=(int)($_POST['comment_id']??0);$status=(string)($_POST['status']??'pending');if(!in_array($status,['pending','approved','rejected'],true))$status='pending';$q=$db->prepare('SELECT c.project_id FROM project_stage_comments c WHERE c.id=? AND c.user_id=?');$q->execute([$cid,$uid]);$pid=(int)$q->fetchColumn();if($pid){$db->prepare('UPDATE project_stage_comments SET status=?,updated_at=? WHERE id=? AND user_id=?')->execute([$status,now(),$cid,$uid]);flash('وضعیت نظر ذخیره شد.');redirect(url('project',['id'=>$pid]));}flash('نظر پیدا نشد.','error');redirect(url('projects'));

        case 'delete_stage_comment':
            $cid=(int)($_POST['comment_id']??0);$q=$db->prepare('SELECT project_id FROM project_stage_comments WHERE id=? AND user_id=?');$q->execute([$cid,$uid]);$pid=(int)$q->fetchColumn();if($pid)$db->prepare('DELETE FROM project_stage_comments WHERE id=? AND user_id=?')->execute([$cid,$uid]);else flash('نظر پیدا نشد.','error');redirect($pid?url('project',['id'=>$pid]):url('projects'));

        case 'file_visibility':
            $source=(string)($_POST['source']??'library');$id=(int)($_POST['file_id']??0);$vis=(string)($_POST['visibility']??'private');if(!in_array($vis,['private','share','public'],true))$vis='private';$show=!empty($_POST['show_in_public_files'])?1:0;$token='';
            if($source==='project'){$q=$db->prepare('SELECT pf.*,p.user_id FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.id=?');$q->execute([$id]);$f=$q->fetch();if(!$f||(int)$f['user_id']!==$uid){flash('فایل پیدا نشد.','error');redirect(url('files'));}$token=(string)($f['share_token']??'');if($vis!=='private'&&$token==='')$token=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');$db->prepare('UPDATE project_files SET visibility=?,share_token=?,show_in_public_files=? WHERE id=?')->execute([$vis,$vis==='private'?'':$token,$vis==='public'?$show:0,$id]);}
            else{$q=$db->prepare('SELECT * FROM user_files WHERE id=? AND user_id=?');$q->execute([$id,$uid]);$f=$q->fetch();if(!$f){flash('فایل پیدا نشد.','error');redirect(url('files'));}$token=(string)($f['share_token']??'');if($vis!=='private'&&$token==='')$token=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');$db->prepare('UPDATE user_files SET visibility=?,share_token=?,show_in_public_files=?,updated_at=? WHERE id=? AND user_id=?')->execute([$vis,$vis==='private'?'':$token,$vis==='public'?$show:0,now(),$id,$uid]);}
            flash('وضعیت انتشار فایل ذخیره شد.');redirect(url('files'));

        case 'delete_project_file':
            $fileId=(int)($_POST['file_id']??0);
            $q=$db->prepare('SELECT pf.*,p.user_id FROM project_files pf JOIN projects p ON p.id=pf.project_id WHERE pf.id=?');$q->execute([$fileId]);$pf=$q->fetch();
            if($pf && (int)$pf['user_id']===$uid){
                $path=managed_upload_path($config,(string)($pf['stored_name']??''),false);
                if($path===null){flash('نام ذخیره‌شده فایل معتبر نیست؛ فایل و رکورد حفظ شدند.','error');redirect(url('project',['id'=>$pf['project_id']]));}
                try{storage_transactional_file_delete($db,$config,$path,function()use($db,$fileId){$db->prepare('DELETE FROM project_files WHERE id=?')->execute([$fileId]);});flash('فایل پروژه حذف شد.');}catch(Throwable $e){flash('حذف امن فایل انجام نشد؛ فایل و رکورد حفظ شدند.','error');}
                redirect(url('project',['id'=>$pf['project_id']]));
            }
            redirect(url('projects'));

        case 'delete_project':
            $id=(int)($_POST['id']??0);if(professional_trash_entity($db,$uid,'project',$id))flash('پروژه به سطل زباله منتقل شد؛ فایل‌های خصوصی برای امکان بازیابی نگه داشته شدند.');else flash('انتقال پروژه به سطل زباله انجام نشد؛ داده‌ها حفظ شدند.','error');redirect(url('projects'));

        case 'save_link':
            $id=(int)($_POST['id']??0); $title=trim((string)($_POST['title']??''));
            if($id>0&&!owned_row($db,'links',$id,$uid)){flash('پیوند برای ویرایش پیدا نشد.','error');redirect(url('links'));}
            $rawUrl=normalize_http_url($_POST['url']??'');
            $linkUrl=!empty($_POST['clean_tracking'])?strip_tracking_parameters($rawUrl):$rawUrl;
            $norm=normalized_link_url($linkUrl);
            $type=$_POST['link_type']??'website'; $folder=trim((string)($_POST['folder']??'')); $desc=trim((string)($_POST['description']??'')); $favicon=normalize_http_url($_POST['favicon_url']??'');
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
            redirect($id?url('link',['id'=>$id]):url('links'));

        case 'delete_link':
            $id=(int)($_POST['id']??0);if(professional_trash_entity($db,$uid,'link',$id))flash('پیوند به سطل زباله منتقل شد.');else flash('انتقال پیوند به سطل زباله انجام نشد؛ داده‌ها حفظ شدند.','error');redirect(url('links'));

        case 'add_link_type':
            $label=trim((string)($_POST['type_label']??''));$icon=trim((string)($_POST['type_icon']??''))?:'◇';$key=slug_key($_POST['type_key']??$label);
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
                'folder_prefix'=>trim((string)($_POST['folder_prefix']??'')),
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
            $summary=[];$finished=0;$deadline=microtime(true)+10;foreach($batch as $row){if(microtime(true)>=$deadline)break;$finished++;$result=check_link_health((string)$row['url'],(int)($config['link_health_timeout']??6));$status=apply_link_health_result($db,$uid,(int)$row['id'],$result);$summary[$status]=($summary[$status]??0)+1;}
            $parts=[];foreach($summary as $st=>$count){$parts[]=(link_health_meta($st)[0]).': '.$count;}flash($finished.' پیوند بررسی شد'.($finished<count($batch)?'؛ ادامه را دوباره اجرا کنید.':'').($parts?' — '.implode('، ',$parts):''));redirect(url('links'));

        case 'update_link_from_redirect':
            $id=(int)($_POST['id']??0);$r=owned_row($db,'links',$id,$uid);
            if($r && !empty($r['final_url'])){$new=strip_tracking_parameters((string)$r['final_url']);$db->prepare("UPDATE links SET url=?,normalized_url=?,final_url='',health_status='unknown',http_status=NULL,last_checked_at=NULL,failure_count=0,last_error='',updated_at=? WHERE id=? AND user_id=?")->execute([$new,normalized_link_url($new),now(),$id,$uid]);flash('آدرس پیوند به مقصد جدید به‌روزرسانی شد.');}
            redirect(url('link',['id'=>$id]));

        case 'delete_dead_links':
            $q=$db->prepare("SELECT COUNT(*) FROM links WHERE user_id=? AND health_status='dead' AND failure_count>=3");$q->execute([$uid]);$count=(int)$q->fetchColumn();
            $rows=$db->prepare("SELECT id FROM links WHERE user_id=? AND health_status='dead' AND failure_count>=3 ORDER BY id LIMIT 100");$rows->execute([$uid]);$done=0;foreach($rows->fetchAll(PDO::FETCH_COLUMN) as $dead)if(professional_trash_entity($db,$uid,'link',(int)$dead))$done++;flash(fa_digits($done).' پیوند به سطل زباله رفت.');redirect(url('link-cleanup'));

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
            $id=(int)($_POST['id']??0);if($id>0&&!owned_row($db,'workflow_templates',$id,$uid)){flash('قالب برای ویرایش پیدا نشد.','error');redirect(url('templates'));}$title=trim((string)($_POST['title']??'')) ?: 'قالب بدون عنوان'; $desc=trim((string)($_POST['description']??''));$projectId=(int)($_POST['project_id']??0);if($projectId&&!owned_row($db,'projects',$projectId,$uid))$projectId=0;$mode=(string)($_POST['template_mode']??'stages');if(!in_array($mode,['stages','checklist'],true))$mode='stages';
            if($id && owned_row($db,'workflow_templates',$id,$uid)) { professional_snapshot_entity($db,$uid,'template',$id); $db->prepare('UPDATE workflow_templates SET title=?,description=?,project_id=?,template_mode=?,updated_at=? WHERE id=? AND user_id=?')->execute([$title,$desc,$projectId?:null,$mode,now(),$id,$uid]); }
            else { $db->prepare('INSERT INTO workflow_templates(user_id,title,description,project_id,template_mode,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$uid,$title,$desc,$projectId?:null,$mode,now(),now()]); $id=(int)$db->lastInsertId(); }
            redirect(url('template',['id'=>$id]));

        case 'add_template_stage':
            $templateId=(int)($_POST['template_id']??0); $parentStageId=max(0,(int)($_POST['parent_stage_id']??0)); $title=trim((string)($_POST['title']??'')); $desc=trim((string)($_POST['description']??'')); $linkUrl=normalize_http_url($_POST['link_url']??'');
            if($title!=='' && owned_row($db,'workflow_templates',$templateId,$uid)) {
                if($parentStageId){$pq=$db->prepare('SELECT id FROM workflow_template_stages WHERE id=? AND template_id=?');$pq->execute([$parentStageId,$templateId]);if(!$pq->fetchColumn())$parentStageId=0;}
                $s=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM workflow_template_stages WHERE template_id=? AND COALESCE(parent_stage_id,0)=?'); $s->execute([$templateId,$parentStageId]);
                $db->prepare('INSERT INTO workflow_template_stages(template_id,parent_stage_id,title,description,link_url,position) VALUES(?,?,?,?,?,?)')->execute([$templateId,$parentStageId?:null,$title,$desc,$linkUrl,(int)$s->fetchColumn()]);
                $db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$templateId]);
                if($parentStageId)recalc_template_parent_completion($db,$parentStageId);sync_template_applications($db,$templateId);
            }
            redirect(url('template',['id'=>$templateId]));

        case 'edit_template_stage':
            $stageId=(int)($_POST['stage_id']??0); $title=trim((string)($_POST['title']??'')); $desc=trim((string)($_POST['description']??'')); $linkUrl=normalize_http_url($_POST['link_url']??'');
            $s=$db->prepare('SELECT wts.template_id,wt.user_id FROM workflow_template_stages wts JOIN workflow_templates wt ON wt.id=wts.template_id WHERE wts.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid && $title!=='') {
                try{
                    db_begin_write_transaction($db);
                    $db->prepare('UPDATE workflow_template_stages SET title=?,description=?,link_url=? WHERE id=?')->execute([$title,$desc,$linkUrl,$stageId]);
                    sync_template_stage_to_project_items($db,$stageId);
                    sync_template_applications($db,(int)$stage['template_id']);
                    $db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$stage['template_id']]);
                    $db->commit();
                    flash('مرحله قالب ویرایش شد.');
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('ویرایش مرحله قالب انجام نشد و داده‌ها حفظ شدند.','error');}
            }else{flash('مرحله قالب معتبر نیست یا عنوان خالی است.','error');}
            redirect(url('template',['id'=>$stage['template_id'] ?? 0]));

        case 'toggle_template_stage':
            $stageId=(int)($_POST['stage_id']??0);$q=$db->prepare('SELECT wts.*,wt.user_id FROM workflow_template_stages wts JOIN workflow_templates wt ON wt.id=wts.template_id WHERE wts.id=?');$q->execute([$stageId]);$st=$q->fetch();if($st&&(int)$st['user_id']===$uid){$done=!empty($st['is_done'])?0:1;$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done,$done?now():null,$stageId]);sync_template_stage_to_project_items($db,$stageId);recalc_template_parent_completion($db,$stageId);$db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$st['template_id']]);}redirect(url('template',['id'=>$st['template_id']??0]));

        case 'delete_template_stage':
            $stageId=(int)($_POST['stage_id']??0);
            $s=$db->prepare('SELECT wts.template_id,wt.user_id FROM workflow_template_stages wts JOIN workflow_templates wt ON wt.id=wts.template_id WHERE wts.id=?'); $s->execute([$stageId]); $stage=$s->fetch();
            if($stage && (int)$stage['user_id']===$uid) { try{db_begin_write_transaction($db);$pq=$db->prepare('SELECT parent_stage_id FROM workflow_template_stages WHERE id=?');$pq->execute([$stageId]);$parent=(int)$pq->fetchColumn();if(!delete_scoped_tree_rows($db,'template',$stageId,(int)$stage['template_id']))throw new RuntimeException('tree delete failed');if($parent)recalc_template_parent_completion($db,$parent,(int)$stage['template_id']);sync_template_applications($db,(int)$stage['template_id']);$db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),(int)$stage['template_id']]);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('حذف مرحلهٔ قالب انجام نشد و داده‌ها حفظ شدند.','error');} }
            redirect(url('template',['id'=>$stage['template_id'] ?? 0]));

        case 'create_project_from_template':
            flash('ساخت پروژه از قالب حذف شده است؛ قالب را از داخل یک مرحله پروژه اعمال کن.','error');
            redirect(url('templates'));

        case 'apply_template_to_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$templateId=(int)($_POST['template_id']??0);
            $q=$db->prepare('SELECT ps.id,ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$stage=$q->fetch();
            $tpl=owned_row($db,'workflow_templates',$templateId,$uid);
            if($stage && (int)$stage['user_id']===$uid && $tpl){
                try{
                    db_begin_write_transaction($db);
                    $db->prepare('DELETE FROM project_stage_template_items WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('DELETE FROM project_stage_checklist_items WHERE stage_id=?')->execute([$stageId]);$db->prepare('DELETE FROM project_stage_checklist_links WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('INSERT OR REPLACE INTO project_stage_template_links(project_id,stage_id,template_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([(int)$stage['project_id'],$stageId,$templateId,now(),now()]);
                $q=$db->prepare('SELECT * FROM workflow_template_stages WHERE template_id=? ORDER BY COALESCE(parent_stage_id,0),position,id');$q->execute([$templateId]);
                $ins=$db->prepare('INSERT INTO project_stage_template_items(project_id,stage_id,template_id,template_stage_id,parent_template_stage_id,title,description,link_url,position,is_done,completed_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                foreach($q as$it){$done=!empty($it['is_done'])?1:0;$ins->execute([(int)$stage['project_id'],$stageId,$templateId,(int)$it['id'],(int)($it['parent_stage_id']??0)?:null,$it['title'],$it['description']??'',$it['link_url']??'',(int)$it['position'],$done,$done?($it['completed_at']??now()):null,now(),now()]);}
                recalc_project_stage_completion($db,$stageId);
                $db->commit();
                flash('قالب به این مرحله اضافه شد.');
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('اعمال قالب انجام نشد و داده‌ها حفظ شدند.','error');}
                redirect(url('project',['id'=>(int)$stage['project_id']]));
            }
            redirect(url('projects'));

        case 'apply_checklist_to_project_stage':
            $stageId=(int)($_POST['stage_id']??0);$checklistId=(int)($_POST['checklist_id']??0);
            $q=$db->prepare('SELECT ps.id,ps.project_id,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$stageId]);$stage=$q->fetch();
            $checklist=owned_row($db,'checklists',$checklistId,$uid);
            if($stage && (int)$stage['user_id']===$uid && $checklist){
                try{
                    db_begin_write_transaction($db);
                    $db->prepare('DELETE FROM project_stage_template_items WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('DELETE FROM project_stage_template_links WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('DELETE FROM project_stage_checklist_items WHERE stage_id=?')->execute([$stageId]);
                $db->prepare('INSERT OR REPLACE INTO project_stage_checklist_links(project_id,stage_id,checklist_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([(int)$stage['project_id'],$stageId,$checklistId,now(),now()]);
                ensure_project_stage_checklist_sync($db,$stageId);
                recalc_project_stage_completion($db,$stageId);
                $db->commit();
                flash('چک‌لیست به این مرحله اضافه شد.');
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('اعمال چک‌لیست انجام نشد و داده‌ها حفظ شدند.','error');}
                redirect(url('project',['id'=>(int)$stage['project_id']]));
            }
            redirect(url('projects'));

        case 'toggle_project_template_item':
            $itemId=(int)($_POST['item_id']??0);
            $q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_template_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$itemId]);$it=$q->fetch();
            if($it && (int)$it['user_id']===$uid){
                try{
                    db_begin_write_transaction($db);
                    $done=!empty($it['is_done'])?0:1;
                    if(!empty($it['sync_enabled']) && !empty($it['template_stage_id'])){$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done,$done?now():null,(int)$it['template_stage_id']]);sync_template_stage_to_project_items($db,(int)$it['template_stage_id']);}
                    else{$db->prepare('UPDATE project_stage_template_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$done?now():null,now(),$itemId]);}
                    recalc_project_stage_completion($db,(int)$it['stage_id']);
                    $db->commit();
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('تغییر وضعیت انجام نشد و داده‌ها حفظ شدند.','error');}
                redirect(url('project',['id'=>(int)$it['project_id']]));
            }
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
            if($it&&(int)$it['user_id']===$uid){
                try{
                    db_begin_write_transaction($db);
                    $done=!empty($it['is_done'])?0:1;
                    if(!empty($it['sync_enabled'])&&!empty($it['checklist_item_id'])){$db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$done?now():null,now(),(int)$it['checklist_item_id']]);recalc_checklist_item_completion($db,(int)$it['checklist_item_id']);sync_checklist_completion($db,(int)$it['checklist_id']);sync_checklist_item_to_project_items($db,(int)$it['checklist_item_id']);}
                    else{$db->prepare('UPDATE project_stage_checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$done?now():null,now(),$itemId]);}
                    recalc_project_stage_completion($db,(int)$it['stage_id']);
                    $db->commit();
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash('تغییر وضعیت انجام نشد و داده‌ها حفظ شدند.','error');}
                redirect(url('project',['id'=>(int)$it['project_id']]));
            }
            redirect(url('projects'));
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
            $id=(int)($_POST['id']??0);if(professional_trash_entity($db,$uid,'template',$id))flash('قالب به سطل زباله منتقل شد.');else flash('انتقال قالب به سطل زباله انجام نشد؛ داده‌ها حفظ شدند.','error');redirect(url('templates'));

        case 'restore_trash':
            $trashId=(int)($_POST['trash_id']??0);[$ok,$msg]=professional_restore_trash($db,$uid,$trashId);flash($msg,$ok?'success':'error');redirect(($_POST['return_to']??'')==='link-trash'?url('links',['view'=>'trash']):url('archive'));

        case 'purge_trash':
            $trashId=(int)($_POST['trash_id']??0);[$ok,$msg]=professional_purge_trash($db,$config,$uid,$trashId);flash($msg,$ok?'success':'error');redirect(($_POST['return_to']??'')==='link-trash'?url('links',['view'=>'trash']):url('archive'));

        case 'bulk_action':
            $type=(string)($_POST['entity_type']??'');$operation=(string)($_POST['operation']??'');$rawIds=is_array($_POST['ids']??null)?$_POST['ids']:[];$ids=array_slice(array_values(array_unique(array_filter(array_map('intval',$rawIds),fn($v)=>$v>0))),0,500);$cfg=professional_entity_config($type);$done=0;
            if(!$cfg||!$ids){flash('موردی برای عملیات گروهی انتخاب نشده است.','error');redirect(url('bulk',['type'=>$type]));}
            [$table]=$cfg;
            foreach($ids as$id){if(!owned_row($db,$table,$id,$uid))continue;if($operation==='archive'&&in_array($type,['note','checklist','project'],true)){$db->prepare("UPDATE $table SET is_archived=1,updated_at=? WHERE id=? AND user_id=?")->execute([now(),$id,$uid]);$done++;continue;}if($operation==='trash'&&professional_trash_entity($db,$uid,$type,$id))$done++;}
            flash(fa_digits($done).' مورد پردازش شد.');redirect(url('bulk',['type'=>$type]));

        case 'create_backup':
            if(!user_is_admin($db,$uid)){flash('فقط مدیر می‌تواند Backup سراسری بسازد.','error');redirect(url('settings',['tab'=>'data']));}
            [$ok,$msg]=professional_create_backup($db,$config);flash($ok?'Backup امن ساخته شد: '.$msg:$msg,$ok?'success':'error');redirect(url('settings',['tab'=>'data']));

        case 'delete_backup':
            if(!user_is_admin($db,$uid)){flash('فقط مدیر می‌تواند Backup سراسری را حذف کند.','error');redirect(url('settings',['tab'=>'data']));}
            $name=(string)($_POST['backup_name']??'');$ok=professional_delete_backup($config,$name);flash($ok?'Backup حذف شد.':'فایل Backup پیدا نشد.',$ok?'success':'error');redirect(url('settings',['tab'=>'data']));

        case 'restore_backup':
            if(!user_is_admin($db,$uid)){flash('فقط مدیر می‌تواند Backup را بازگردانی کند.','error');redirect(url('settings',['tab'=>'data']));}
            [$ok,$msg]=professional_restore_backup($config,$db,(string)($_POST['backup_name']??''));
            if($ok){logout_user();redirect('login.php');}flash($msg,'error');redirect(url('settings',['tab'=>'data']));

        case 'add_stage_dependency':
            $stageId=(int)($_POST['stage_id']??0);$depends=(int)($_POST['depends_on_stage_id']??0);
            $q=$db->prepare('SELECT a.project_id,p.user_id FROM project_stages a JOIN projects p ON p.id=a.project_id WHERE a.id=?');$q->execute([$stageId]);$a=$q->fetch();
            $q=$db->prepare('SELECT project_id FROM project_stages WHERE id=?');$q->execute([$depends]);$depProject=(int)$q->fetchColumn();
            if($a&&(int)$a['user_id']===$uid&&$stageId!==$depends&&$depProject===(int)$a['project_id']){
                try{
                    db_begin_write_transaction($db);
                    if(professional_dependency_would_cycle($db,$stageId,$depends))throw new InvalidArgumentException('این وابستگی یک چرخه می‌سازد و ذخیره نشد.');
                    $ins=$db->prepare('INSERT OR IGNORE INTO project_stage_dependencies(stage_id,depends_on_stage_id,created_at) VALUES(?,?,?)');$ins->execute([$stageId,$depends,now()]);
                    if($ins->rowCount()===0)throw new InvalidArgumentException('این وابستگی قبلاً ثبت شده است.');
                    if(professional_stage_blocked($db,$stageId)){$db->prepare('UPDATE project_stages SET is_done=0,completed_at=NULL,updated_at=? WHERE id=?')->execute([now(),$stageId]);$parent=$db->prepare('SELECT COALESCE(parent_stage_id,0) FROM project_stages WHERE id=?');$parent->execute([$stageId]);if($parentId=(int)$parent->fetchColumn())recalc_project_stage_completion($db,$parentId,true);}
                    professional_log($db,$uid,'dependency.add','وابستگی مرحله اضافه شد.',(int)$a['project_id'],'stage',$stageId);
                    $db->commit();
                    flash('وابستگی مرحله اضافه شد.');
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();flash($e instanceof InvalidArgumentException?$e->getMessage():'افزودن وابستگی انجام نشد و داده‌ها حفظ شدند.','error');}
                redirect(url('project',['id'=>(int)$a['project_id']]));
            }
            flash('وابستگی معتبر نیست.','error');redirect(url('projects'));

        case 'delete_stage_dependency':
            $stageId=(int)($_POST['stage_id']??0);$depends=(int)($_POST['depends_on_stage_id']??0);$q=$db->prepare('SELECT a.project_id,p.user_id FROM project_stages a JOIN projects p ON p.id=a.project_id WHERE a.id=?');$q->execute([$stageId]);$a=$q->fetch();if($a&&(int)$a['user_id']===$uid){$db->prepare('DELETE FROM project_stage_dependencies WHERE stage_id=? AND depends_on_stage_id=?')->execute([$stageId,$depends]);flash('وابستگی حذف شد.');redirect(url('project',['id'=>(int)$a['project_id']]));}redirect(url('projects'));

        case 'restore_entity_version':
            $vid=(int)($_POST['version_id']??0);$q=$db->prepare('SELECT * FROM entity_versions WHERE id=? AND user_id=?');$q->execute([$vid,$uid]);$v=$q->fetch();if(!$v){flash('نسخه پیدا نشد.','error');redirect(url('settings',['tab'=>'data']));}
            $snap=json_decode((string)$v['snapshot_json'],true);$entity=$snap['entity']??null;$cfg=professional_entity_config((string)$v['entity_type']);if(!$cfg||!is_array($entity)){flash('Snapshot معتبر نیست.','error');redirect(url('settings',['tab'=>'data']));}
            [$table]=$cfg;$id=(int)$v['entity_id'];$current=owned_row($db,$table,$id,$uid);if(!$current){flash('موجودیت اصلی دیگر وجود ندارد؛ Restore خودکار انجام نشد.','error');redirect(url('settings',['tab'=>'data']));}
            professional_snapshot_entity($db,$uid,(string)$v['entity_type'],$id);
            $allowed=array_values(array_intersect(array_keys($current),array_keys($entity)));$allowed=array_values(array_filter($allowed,fn($c)=>!in_array($c,['id','user_id','created_at'],true)));if($allowed){$sets=implode(',',array_map(fn($c)=>$c.'=?',$allowed));$vals=array_map(fn($c)=>$entity[$c]??null,$allowed);$vals[]=$id;$vals[]=$uid;$db->prepare("UPDATE $table SET $sets WHERE id=? AND user_id=?")->execute($vals);}flash('مشخصات اصلی نسخه انتخاب‌شده بازگردانی شد؛ زیرآیتم‌ها تغییری نکردند.');redirect(url('settings',['tab'=>'data']));

        case 'share_enable':
        case 'share_regenerate':
        case 'share_update':
        case 'share_disable':
            $type=(string)($_POST['entity_type']??''); $entityId=(int)($_POST['entity_id']??0);
            if($type==='note'&&$action!=='share_disable'&&work_publication($db,'note',$entityId)){flash('اشتراک این یادداشت از بخش انتشار و آدرس دلخواه مدیریت می‌شود.','error');redirect(share_back_url($type,$entityId));}

            if(!share_entity_owned($db,$uid,$type,$entityId)) redirect(url('dashboard'));
            $row=public_share_row($db,$uid,$type,$entityId);
            if($action==='share_disable') {
                if($row) $db->prepare('UPDATE public_shares SET is_active=0,updated_at=? WHERE id=?')->execute([now(),$row['id']]);
                flash('لینک عمومی غیرفعال شد.');
            } else {
                $expiryInput=trim((string)($_POST['expires_jalali']??''));
                $expiryDate=$expiryInput!=='' ? normalize_jalali_or_gregorian_date($expiryInput) : '';
                if($expiryInput!==''&&$expiryDate===''){flash('تاریخ انقضای لینک معتبر نیست؛ تنظیمات قبلی حفظ شد.','error');redirect(share_back_url($type,$entityId));}
                $expiresAt=$expiryDate!=='' ? $expiryDate.' 23:59:59' : null;
                $token=($action==='share_regenerate' || !$row || (int)($row['is_active']??0)!==1) ? make_share_token() : (string)$row['token'];
                $allowFeedback=!empty($_POST['allow_feedback'])?1:0;
                $password=(string)($_POST['share_password']??'');$removePassword=!empty($_POST['remove_password']);$passwordHash=$removePassword?'':($password!==''?password_hash($password,PASSWORD_DEFAULT):(string)($row['password_hash']??''));$passwordHint=$removePassword?'':text_substr(trim((string)($_POST['password_hint']??($row['password_hint']??''))),0,120);
                if($row) {
                    $db->prepare('UPDATE public_shares SET token=?,is_active=1,expires_at=?,allow_feedback=?,password_hash=?,password_hint=?,updated_at=? WHERE id=?')->execute([$token,$expiresAt,$allowFeedback,$passwordHash,$passwordHint,now(),$row['id']]);
                } else {
                    $db->prepare('INSERT INTO public_shares(user_id,entity_type,entity_id,token,is_active,expires_at,allow_feedback,password_hash,password_hint,created_at,updated_at) VALUES(?,?,?,?,1,?,?,?,?,?,?)')->execute([$uid,$type,$entityId,$token,$expiresAt,$allowFeedback,$passwordHash,$passwordHint,now(),now()]);
                }
                flash($action==='share_regenerate'?'لینک عمومی جدید ساخته شد و لینک قبلی باطل شد.':'تنظیمات لینک عمومی ذخیره شد.');
            }
            redirect(share_back_url($type,$entityId));

        case 'public_listing_save':
            $type=(string)($_POST['entity_type']??'');$entityId=(int)($_POST['entity_id']??0);
            if(!public_listing_owned($db,$uid,$type,$entityId)) redirect(url('dashboard'));
            $entity=public_entity_row($db,$type,$entityId,$uid);$row=public_listing_row($db,$uid,$type,$entityId);
            if($type==='note'&&work_publication($db,'note',$entityId)){flash('تنظیمات این یادداشت در بخش انتشار و آدرس دلخواه است.','error');redirect(share_back_url($type,$entityId));}
            $mode=$_POST['publish_mode']??(!empty($_POST['is_public'])?'public':'private');$isPublic=(int)($mode==='public');$private=(int)($mode==='private');$showHome=($isPublic&&!empty($_POST['show_on_home'])&&in_array($type,['project','note','checklist','link'],true))?1:0;$allow=!empty($_POST['allow_feedback'])?1:0;
            $desired=trim((string)($_POST['public_slug']??''));
            $slug=public_unique_slug($db,$type,$desired,(string)($entity['title']??''),$entityId,(int)($row['id']??0));
            if($row){$db->prepare('UPDATE public_listings SET public_slug=?,is_public=?,private_override=?,show_on_home=?,allow_feedback=?,updated_at=? WHERE id=?')->execute([$slug,$isPublic,$private,$showHome,$allow,now(),$row['id']]);}
            else{$db->prepare('INSERT INTO public_listings(user_id,entity_type,entity_id,public_slug,is_public,private_override,show_on_home,allow_feedback,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$uid,$type,$entityId,$slug,$isPublic,$private,$showHome,$allow,now(),now()]);}
            flash($isPublic?'انتشار عمومی ذخیره شد.':($private?'این مورد خصوصی است.':'این مورد از تنظیم دسته پیروی می‌کند.'));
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
            $displayName = normalize_display_name((string)($_POST['display_name'] ?? ''));
            $username = trim((string)($_POST['username'] ?? ''));
            if ($displayName === '' || !valid_username($username)) {
                flash('نام نمایشی و نام کاربری معتبر وارد کن.', 'error');
                redirect(url('settings',['tab'=>'account']));
            }
            try {
                $db->prepare('UPDATE users SET display_name=?,username=?,updated_at=? WHERE id=?')->execute([$displayName,$username,now(),$uid]);
                $_SESSION['user']['display_name'] = $displayName;
                $_SESSION['user']['username'] = $username;
                flash('مشخصات حساب ذخیره شد.');
            } catch (Throwable $e) {
                flash('این نام کاربری قبلاً استفاده شده است.', 'error');
            }
            redirect(url('settings',['tab'=>'account']));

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
                $db->prepare('UPDATE users SET password_hash=?,session_version=session_version+1,updated_at=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT),now(),$uid]);
                $sv=$db->prepare('SELECT session_version FROM users WHERE id=?');$sv->execute([$uid]);$_SESSION['user']['session_version']=(int)$sv->fetchColumn();
                session_regenerate_id(true);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                flash('رمز عبور با موفقیت تغییر کرد.');
            }
            redirect(url('settings',['tab'=>'account']));

        default:
            mininote_log_event($config,'warning','Unknown POST action',['action'=>(string)$action]);
            flash('اقدام ناشناخته انجام نشد.','error');
            redirect(url('dashboard'));
    }

<?php
require __DIR__ . '/app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function action_json(array $data, int $status = 200): void
{
    global $db;
    if($status>=400&&isset($db)&&$db instanceof PDO&&$db->inTransaction())$db->rollBack();
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function action_chunk_dir(array $config): string
{
    $dir = (string)($config['chunk_path'] ?? (($config['data_path'] ?? dirname(__DIR__)) . '/temp/chunks'));
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        action_json(['ok'=>false,'error'=>'پوشه موقت آپلود روی سرور قابل ساخت نیست.'], 500);
    }
    if (!is_writable($dir)) action_json(['ok'=>false,'error'=>'پوشه موقت آپلود روی سرور قابل نوشتن نیست.'], 500);
    return $dir;
}

function action_cleanup_stale(string $dir): void
{
    $cutoff = time() - 86400;
    foreach (glob($dir . '/*.part') ?: [] as $file) {
        if (is_file($file) && (int)@filemtime($file) < $cutoff) @unlink($file);
    }
}

$user = require_auth();

// v1.2.10: accept both small JSON control requests and ordinary
// application/x-www-form-urlencoded chunk requests. Some shared-host WAFs
// reset a TLS/HTTP2 stream when a JSON body contains a long base64 value.
$contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
    $data = $_POST;
} else {
    $rawInput = (string)file_get_contents('php://input');
    $data = json_decode($rawInput, true);
    if (!is_array($data)) $data = $_POST ?: [];
}
if (!is_array($data)) $data = [];

$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($data['_csrf'] ?? ''));
if ($token === '' || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
    action_json(['ok'=>false,'error'=>'نشست امنیتی منقضی شده است؛ صفحه را تازه‌سازی کن.'], 419);
}

$action = (string)($data['action'] ?? '');
$uid = (int)$user['id'];

function action_require_module(PDO $db,int $uid,string $module,string $ability): void
{
    if(!module_is_enabled($db,$module,user_is_admin($db,$uid))||!advanced_module_can($db,$uid,$module,$ability))action_json(['ok'=>false,'error'=>'نقش شما اجازه این عملیات را ندارد.'],403);
}

function action_source_applied_to_project(PDO $db,string $type,int $id): bool
{
    if($id<1)return false;
    $sql=match($type){'checklist'=>'SELECT 1 FROM project_stage_checklist_links WHERE checklist_id=? LIMIT 1','template'=>'SELECT 1 FROM project_stage_template_links WHERE template_id=? LIMIT 1',default=>''};
    if($sql==='')return false;$q=$db->prepare($sql);$q->execute([$id]);return (bool)$q->fetchColumn();
}

workspace_api($db,$uid,$config,$data);
favorite_metadata_action($db,$uid,$config,$data);
if($action==='workspace_title'){try{$title=workspace_update_title($db,$uid,$data);action_json(['ok'=>true,'title'=>$title]);}catch(Throwable $e){$safe=$e instanceof InvalidArgumentException||$e->getCode()===409;if(!$safe)mininote_log_event($config,'error','Title edit failed',['detail'=>$e->getMessage()]);action_json(['ok'=>false,'error'=>$safe?$e->getMessage():'ذخیره انجام نشد.'],$e->getCode()===409?409:422);}}

// Smart bookmark metadata preview. Values are suggestions only; the user can edit everything before saving.
if ($action === 'link_metadata') {
    action_require_module($db,$uid,'links','create');
    if(security_attempt_limited($db,$config,'private_metadata',(string)$uid,30,100,600))action_json(['ok'=>false,'error'=>'تعداد بررسی‌ها زیاد شده؛ چند دقیقه بعد دوباره تلاش کن.'],429);
    security_record_attempt($db,$config,'private_metadata',(string)$uid,false);
    $url=normalize_http_url((string)($data['url']??''));
    if($url==='') action_json(['ok'=>false,'error'=>'آدرس معتبر وارد کن.'],400);
    $meta=fetch_link_metadata($url,8);
    if(empty($meta['ok'])) action_json(['ok'=>false,'error'=>(string)($meta['error']??'دریافت اطلاعات سایت ناموفق بود.')],422);
    $norm=normalized_link_url((string)($meta['url']??$url));
    $dup=$db->prepare('SELECT id,title FROM links WHERE user_id=? AND normalized_url=? LIMIT 1');$dup->execute([$uid,$norm]);$dupRow=$dup->fetch();
    $meta['duplicate_id']=$dupRow?(int)$dupRow['id']:0;$meta['duplicate_title']=$dupRow?(string)$dupRow['title']:'';
    action_json($meta);
}

// Inline checklist editing shares validation, ownership and atomic sync with POST.
if ($action === 'edit_checklist_item') {
    action_require_module($db,$uid,'checklists','edit');
    $id=(int)($data['item_id']??0);
    $q=$db->prepare('SELECT ci.checklist_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?');$q->execute([$id,$uid]);$listId=(int)$q->fetchColumn();
    if(!$listId)action_json(['ok'=>false,'error'=>'دسترسی به این مورد مجاز نیست.'],403);
    if(action_source_applied_to_project($db,'checklist',$listId))action_require_module($db,$uid,'projects','edit');
    try{
        $item=checklist_update_item($db,$uid,$id,$data);
        action_json(['ok'=>true,'item'=>['id'=>$id,'content'=>$item['content'],'description'=>$item['description'],'link_url'=>$item['link_url'],'reminder_at'=>$item['reminder_at'],'reminder_date'=>jalali_date_only($item['reminder_at']??''),'reminder_time'=>!empty($item['reminder_at'])?date('H:i',strtotime($item['reminder_at'])):'','reminder_label'=>$item['reminder_at']?reminder_display($item['reminder_at']):'','revision'=>checklist_item_revision($item)]]);
    }catch(Throwable $e){
        $status=$e->getCode()===409?409:($e instanceof InvalidArgumentException?422:500);
        if($status===500)mininote_log_event($config,'error','Inline checklist edit failed',['detail'=>$e->getMessage()]);
        $payload=['ok'=>false,'error'=>$status===500?'ویرایش ذخیره نشد؛ دوباره تلاش کن.':$e->getMessage()];
        if($status===409){$rq=$db->prepare('SELECT * FROM checklist_items WHERE id=?');$rq->execute([$id]);$cur=$rq->fetch();if($cur)$payload['current_revision']=checklist_item_revision($cur);}
        action_json($payload,$status);
    }
}

// v1.4.2: lightweight toggle endpoint used by the UI to avoid a full page POST + redirect + render.
if ($action === 'quick_toggle') {
    $kind=(string)($data['kind']??'');
    $toggleModule=['checklist_item'=>'checklists','project_stage'=>'projects','template_stage'=>'templates','project_template_item'=>'projects','project_checklist_item'=>'projects'][$kind]??'';
    if($toggleModule==='')action_json(['ok'=>false,'error'=>'نوع عملیات ناشناخته است.'],400);action_require_module($db,$uid,$toggleModule,'edit');
    if($kind==='project_template_item')action_require_module($db,$uid,'templates','edit');
    if($kind==='project_checklist_item')action_require_module($db,$uid,'checklists','edit');
    $id=(int)($data['id']??0);
    if($id<1) action_json(['ok'=>false,'error'=>'شناسه نامعتبر است.'],400);

    try {
        db_begin_write_transaction($db);
        if($kind==='checklist_item'){
            $q=$db->prepare('SELECT ci.*,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=?');$q->execute([$id]);$r=$q->fetch();
            if(!$r||(int)$r['user_id']!==$uid)action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
            if(action_source_applied_to_project($db,'checklist',(int)$r['checklist_id']))action_require_module($db,$uid,'projects','edit');
            professional_snapshot_entity($db,$uid,'checklist',(int)$r['checklist_id']);
            $done=!empty($r['is_done'])?0:1;$ts=$done?now():null;
            $db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$ts,now(),$id]);
            recalc_checklist_item_completion($db,$id);sync_checklist_completion($db,(int)$r['checklist_id']);sync_checklist_item_to_project_items($db,$id);
            $state=$db->prepare('SELECT is_done,completed_at FROM checklist_items WHERE id=?');$state->execute([$id]);$cur=$state->fetch()?:[];$db->commit();action_json(['ok'=>true,'done'=>!empty($cur['is_done']),'completed_at'=>$cur['completed_at']??null,'checklist_state'=>checklist_ui_state($db,$uid,(int)$r['checklist_id'])]);
        }
        if($kind==='project_stage'){
            $q=$db->prepare('SELECT ps.*,p.user_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=?');$q->execute([$id]);$r=$q->fetch();
            if(!$r||(int)$r['user_id']!==$uid)action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
            $done=!empty($r['is_done'])?0:1;
            if($done && function_exists('professional_stage_blocked') && professional_stage_blocked($db,$id)) action_json(['ok'=>false,'error'=>'ابتدا پیش‌نیازهای این مرحله را تکمیل کن.'],409);
            professional_snapshot_entity($db,$uid,'project',(int)$r['project_id']);
            $ts=$done?now():null;$db->prepare('UPDATE project_stages SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$ts,now(),$id]);$db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),(int)$r['project_id']]);
            recalc_project_stage_completion($db,$id);
            $state=project_ui_state($db,$uid,(int)$r['project_id']);$actual=$kind==='project_stage'?array_values(array_filter($state['stages'],fn($v)=>$v['id']===$id)):array_values(array_filter($state['items'],fn($v)=>$v['id']===$id&&$v['kind']===$kind));$cur=$actual[0]??['done'=>(bool)$done,'completed_at'=>$ts];$db->commit();action_json(['ok'=>true,'done'=>$cur['done'],'completed_at'=>$cur['completed_at'],'project_state'=>$state]);
        }
        if($kind==='template_stage'){
            $q=$db->prepare('SELECT s.*,t.user_id FROM workflow_template_stages s JOIN workflow_templates t ON t.id=s.template_id WHERE s.id=?');$q->execute([$id]);$r=$q->fetch();
            if(!$r||(int)$r['user_id']!==$uid)action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
            if(action_source_applied_to_project($db,'template',(int)$r['template_id']))action_require_module($db,$uid,'projects','edit');
            $done=!empty($r['is_done'])?0:1;$ts=$done?now():null;$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done,$ts,$id]);
            sync_template_stage_to_project_items($db,$id);recalc_template_parent_completion($db,$id);$db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),(int)$r['template_id']]);
            $state=$db->prepare('SELECT is_done,completed_at FROM workflow_template_stages WHERE id=?');$state->execute([$id]);$cur=$state->fetch()?:[];$db->commit();action_json(['ok'=>true,'done'=>!empty($cur['is_done']),'completed_at'=>$cur['completed_at']??null]);
        }
        if($kind==='project_template_item'){
            $q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_template_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$id]);$r=$q->fetch();
            if(!$r||(int)$r['user_id']!==$uid)action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
            $done=!empty($r['is_done'])?0:1;$ts=$done?now():null;
            if(!empty($r['sync_enabled'])&&!empty($r['template_stage_id'])){$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done,$ts,(int)$r['template_stage_id']]);sync_template_stage_to_project_items($db,(int)$r['template_stage_id']);recalc_template_parent_completion($db,(int)$r['template_stage_id']);}
            else{$db->prepare('UPDATE project_stage_template_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$ts,now(),$id]);}
            recalc_project_stage_completion($db,(int)$r['stage_id']);$state=project_ui_state($db,$uid,(int)$r['project_id']);$actual=$kind==='project_stage'?array_values(array_filter($state['stages'],fn($v)=>$v['id']===$id)):array_values(array_filter($state['items'],fn($v)=>$v['id']===$id&&$v['kind']===$kind));$cur=$actual[0]??['done'=>(bool)$done,'completed_at'=>$ts];$db->commit();action_json(['ok'=>true,'done'=>$cur['done'],'completed_at'=>$cur['completed_at'],'project_state'=>$state]);
        }
        if($kind==='project_checklist_item'){
            $q=$db->prepare('SELECT i.*,p.user_id FROM project_stage_checklist_items i JOIN projects p ON p.id=i.project_id WHERE i.id=?');$q->execute([$id]);$r=$q->fetch();
            if(!$r||(int)$r['user_id']!==$uid)action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
            $done=!empty($r['is_done'])?0:1;$ts=$done?now():null;
            if(!empty($r['sync_enabled'])&&!empty($r['checklist_item_id'])){$db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$ts,now(),(int)$r['checklist_item_id']]);recalc_checklist_item_completion($db,(int)$r['checklist_item_id']);sync_checklist_completion($db,(int)$r['checklist_id']);sync_checklist_item_to_project_items($db,(int)$r['checklist_item_id']);}
            else{$db->prepare('UPDATE project_stage_checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done,$ts,now(),$id]);}
            recalc_project_stage_completion($db,(int)$r['stage_id']);$state=project_ui_state($db,$uid,(int)$r['project_id']);$actual=$kind==='project_stage'?array_values(array_filter($state['stages'],fn($v)=>$v['id']===$id)):array_values(array_filter($state['items'],fn($v)=>$v['id']===$id&&$v['kind']===$kind));$cur=$actual[0]??['done'=>(bool)$done,'completed_at'=>$ts];$db->commit();action_json(['ok'=>true,'done'=>$cur['done'],'completed_at'=>$cur['completed_at'],'project_state'=>$state]);
        }
        action_json(['ok'=>false,'error'=>'نوع عملیات ناشناخته است.'],400);
    } catch(Throwable $e) {
        if($db->inTransaction())$db->rollBack();
        mininote_log_event($config,'error','Quick toggle failed',['detail'=>$e->getMessage()]);
        action_json(['ok'=>false,'error'=>'ذخیره وضعیت انجام نشد.'],500);
    }
}

// Shared, reliable mobile reorder: swap one item with its previous/next sibling.
if ($action === 'move_item') {
    $type=(string)($data['type']??'');$id=(int)($data['id']??0);$direction=(string)($data['direction']??'');
    $moveModule=['project'=>'projects','template'=>'templates','checklist'=>'checklists'][$type]??'';if($moveModule!=='')action_require_module($db,$uid,$moveModule,'edit');
    if(!$id||!in_array($direction,['up','down'],true))action_json(['ok'=>false,'error'=>'درخواست جابه‌جایی نامعتبر است.'],400);
    $map=[
      'project'=>['table'=>'project_stages','owner'=>'project_id','parent'=>'parent_stage_id','ownerSql'=>'SELECT ps.project_id,COALESCE(ps.parent_stage_id,0) parent_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=? AND p.user_id=?'],
      'template'=>['table'=>'workflow_template_stages','owner'=>'template_id','parent'=>'parent_stage_id','ownerSql'=>'SELECT s.template_id,COALESCE(s.parent_stage_id,0) parent_id FROM workflow_template_stages s JOIN workflow_templates t ON t.id=s.template_id WHERE s.id=? AND t.user_id=?'],
      'checklist'=>['table'=>'checklist_items','owner'=>'checklist_id','parent'=>'parent_item_id','ownerSql'=>'SELECT ci.checklist_id,COALESCE(ci.parent_item_id,0) parent_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?'],
    ];
    if(!isset($map[$type]))action_json(['ok'=>false,'error'=>'نوع جابه‌جایی نامعتبر است.'],400);
    $cfg=$map[$type];$q=$db->prepare($cfg['ownerSql']);$q->execute([$id,$uid]);$ctx=$q->fetch();
    if(!$ctx)action_json(['ok'=>false,'error'=>'دسترسی به این مورد مجاز نیست.'],403);
    $ownerId=(int)$ctx[$cfg['owner']];$parentId=(int)$ctx['parent_id'];
    if(in_array($type,['checklist','template'],true)&&action_source_applied_to_project($db,$type,$ownerId))action_require_module($db,$uid,'projects','edit');
    $parentCol=$cfg['parent'];$ownerCol=$cfg['owner'];$table=$cfg['table'];
    $siblings=$db->prepare("SELECT id,position FROM $table WHERE $ownerCol=? AND COALESCE($parentCol,0)=? ORDER BY position,id");
    $siblings->execute([$ownerId,$parentId]);$rows=$siblings->fetchAll();$at=-1;
    foreach($rows as$i=>$r)if((int)$r['id']===$id){$at=$i;break;}
    $target=$direction==='up'?$at-1:$at+1;
    if($at<0||$target<0||$target>=count($rows))action_json(['ok'=>true,'changed'=>false]);
    $db->beginTransaction();
    try{
      // Normalize the sibling positions first, then swap the two requested rows.
      $upd=$db->prepare("UPDATE $table SET position=? WHERE id=?");
      foreach($rows as$i=>$r)$upd->execute([$i,(int)$r['id']]);
      $upd->execute([$target,$id]);$upd->execute([$at,(int)$rows[$target]['id']]);
      $db->commit();
      if($type==='checklist'){sync_checklist_applications($db,$ownerId);}
      elseif($type==='template'){sync_template_applications($db,$ownerId);}
      elseif($type==='project'){recalc_project_stage_completion($db,$id);}
      action_json(['ok'=>true,'changed'=>true]);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();action_json(['ok'=>false,'error'=>'جابه‌جایی ذخیره نشد.'],500);}
}

// Existing drag/drop reorder API.
if ($action === 'reorder') {
    if (!is_array($data['ids'] ?? null)) action_json(['ok'=>false,'error'=>'داده مرتب‌سازی نامعتبر است.'], 400);
    $type = (string)($data['type'] ?? '');
    $reorderModule=['project'=>'projects','template'=>'templates','checklist'=>'checklists'][$type]??'';if($reorderModule!=='')action_require_module($db,$uid,$reorderModule,'edit');
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $data['ids'])))),0,2000);
    $map = [
        'checklist'=>['table'=>'checklist_items','ownerSql'=>'SELECT ci.checklist_id owner_id,COALESCE(ci.parent_item_id,0) parent_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?'],
        'project'=>['table'=>'project_stages','ownerSql'=>'SELECT ps.project_id owner_id,COALESCE(ps.parent_stage_id,0) parent_id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=? AND p.user_id=?'],
        'template'=>['table'=>'workflow_template_stages','ownerSql'=>'SELECT s.template_id owner_id,COALESCE(s.parent_stage_id,0) parent_id FROM workflow_template_stages s JOIN workflow_templates t ON t.id=s.template_id WHERE s.id=? AND t.user_id=?'],
    ];
    if (!isset($map[$type])) action_json(['ok'=>false,'error'=>'نوع مرتب‌سازی نامعتبر است.'], 400);
    $cfg = $map[$type];
    $containerId=0;$expectedParent=0;
    if($ids){
        $contextQ=$db->prepare($cfg['ownerSql']);$contextQ->execute([$ids[0],$uid]);$context=$contextQ->fetch();
        if(!$context)action_json(['ok'=>false,'error'=>'دسترسی به این مرتب‌سازی مجاز نیست.'],403);
        $containerId=(int)$context['owner_id'];$expectedParent=(int)$context['parent_id'];
        if(in_array($type,['checklist','template'],true)&&action_source_applied_to_project($db,$type,$containerId))action_require_module($db,$uid,'projects','edit');
    }
    $db->beginTransaction();
    try {
        $own = $db->prepare($cfg['ownerSql']);
        $upd = $db->prepare('UPDATE '.$cfg['table'].' SET position=? WHERE id=?');
        foreach ($ids as $pos=>$id) {
            $own->execute([$id,$uid]);
            $context=$own->fetch();
            if(!$context||(int)$context['owner_id']!==$containerId||(int)$context['parent_id']!==$expectedParent)throw new RuntimeException('forbidden');
            $upd->execute([$pos,$id]);
        }
        if($type==='checklist'&&$containerId)sync_checklist_applications($db,$containerId);if($type==='template'&&$containerId)sync_template_applications($db,$containerId);$db->commit();
        action_json(['ok'=>true]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        action_json(['ok'=>false,'error'=>'مرتب‌سازی ذخیره نشد.'], 403);
    }
}

// JSON/base64 chunk uploader. This deliberately uses action.php and application/json
// because some shared-host WAF/TLS stacks reset multipart or application/octet-stream uploads.
if (str_starts_with($action, 'upload_')) {
    $chunkDir = action_chunk_dir($config);

    if ($action === 'upload_init') {
        action_cleanup_stale($chunkDir);
        $activeUploads=is_array($_SESSION['chunk_uploads']??null)?$_SESSION['chunk_uploads']:[];
        foreach($activeUploads as$activeId=>$activeMeta){$created=(int)($activeMeta['created']??0);$activePath=(string)($activeMeta['path']??'');if($created<time()-86400||$activePath===''||!is_file($activePath)){if($activePath!==''&&is_file($activePath))@unlink($activePath);unset($activeUploads[$activeId]);}}
        $_SESSION['chunk_uploads']=$activeUploads;
        $kind = (string)($data['kind'] ?? '');
        $filename = safe_filename((string)($data['filename'] ?? ''));
        $size = max(0, (int)($data['size'] ?? 0));
        $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
        if (!in_array($kind, ['project','library','bookmarks'], true)) action_json(['ok'=>false,'error'=>'نوع آپلود نامعتبر است.'], 400);
        action_require_module($db,$uid,['project'=>'projects','library'=>'files','bookmarks'=>'links'][$kind],$kind==='project'?'edit':'create');
        if ($filename === '' || $size <= 0) action_json(['ok'=>false,'error'=>'فایل معتبر انتخاب نشده است.'], 400);

        if ($kind === 'project') {
            $projectId = (int)($fields['project_id'] ?? 0);
            if (!$projectId || !owned_row($db, 'projects', $projectId, $uid)) action_json(['ok'=>false,'error'=>'پروژه معتبر نیست.'], 403);
            $max = max(1, (int)($config['max_project_file_mb'] ?? $config['max_project_zip_mb'] ?? 100)) * 1024 * 1024;
            $ext=strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if($ext==='' || in_array($ext,blocked_upload_extensions(),true) || !in_array($ext,allowed_upload_extensions(),true)) action_json(['ok'=>false,'error'=>'این نوع فایل برای پروژه مجاز نیست.'],400);
        } elseif($kind === 'library') {
            $max=max(1,(int)($config['max_library_file_mb']??100))*1024*1024;
            try{work_quota_check($db,$config,$uid,$size);}catch(InvalidArgumentException $e){action_json(['ok'=>false,'error'=>$e->getMessage()],413);}
            $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
            if($ext==='' || in_array($ext,blocked_upload_extensions(),true) || !in_array($ext,allowed_upload_extensions(),true)) action_json(['ok'=>false,'error'=>'این نوع فایل در «فایل‌های من» مجاز نیست.'],400);
        } else {
            $max = max(1, (int)($config['max_bookmarks_file_mb'] ?? 16)) * 1024 * 1024;
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!in_array($ext, ['json','html','htm'], true)) action_json(['ok'=>false,'error'=>'فایل Bookmark باید JSON یا HTML باشد.'], 400);
        }
        if ($size > $max) action_json(['ok'=>false,'error'=>'حجم فایل از سقف برنامه ('.format_bytes($max).') بیشتر است.'], 413);

        $uploadKey=is_string($data['client_upload_key']??null)?$data['client_upload_key']:'';
        $fingerprint=hash('sha256',json_encode([$kind,$filename,$size,$fields],JSON_THROW_ON_ERROR));
        if(preg_match('/^[a-f0-9]{32,64}$/D',$uploadKey))foreach($activeUploads as $activeId=>$existing){
            if(($existing['key']??'')!==$uploadKey)continue;
            if(($existing['fingerprint']??'')!==$fingerprint)action_json(['ok'=>false,'error'=>'مشخصات آپلود با درخواست قبلی متفاوت است.'],409);
            action_json(['ok'=>true,'upload_id'=>$activeId,'received'=>(int)$existing['received'],'chunk_size'=>196608,'min_chunk_size'=>32768,'max_chunk_size'=>524288,'parallel'=>2]);
        }
        if(count($activeUploads)>=5)action_json(['ok'=>false,'error'=>'تعداد آپلودهای نیمه‌تمام زیاد است.'],429);
        $id = bin2hex(random_bytes(20));
        $path = $chunkDir . '/' . $id . '.part';
        $fh = @fopen($path, 'xb');
        if (!$fh) action_json(['ok'=>false,'error'=>'فایل موقت آپلود روی سرور ساخته نشد.'], 500);
        fclose($fh);
        @chmod($path, 0600);
        $_SESSION['chunk_uploads'][$id] = [
            'uid'=>$uid,'kind'=>$kind,'filename'=>$filename,'size'=>$size,'received'=>0,
            'fields'=>$fields,'created'=>time(),'path'=>$path,'key'=>$uploadKey,'fingerprint'=>$fingerprint,
        ];
        // 64 KiB raw becomes ~85 KiB after base64url, keeping the POST body
        // comfortably below common 128 KiB WAF/request-inspection thresholds.
        action_json([
            'ok'=>true,
            'upload_id'=>$id,
            'chunk_size'=>196608,
            'min_chunk_size'=>32768,
            'max_chunk_size'=>524288,
            'parallel'=>2,
            'transport'=>'form-base64url-v3'
        ]);
    }

    $id = preg_replace('/[^a-f0-9]/', '', (string)($data['upload_id'] ?? ''));
    $meta = $_SESSION['chunk_uploads'][$id] ?? null;
    if (!$meta || (int)($meta['uid'] ?? 0) !== $uid) action_json(['ok'=>false,'error'=>'آپلود پیدا نشد یا منقضی شده است.'], 404);
    $uploadKind=(string)($meta['kind']??'');$uploadModule=['project'=>'projects','library'=>'files','bookmarks'=>'links'][$uploadKind]??'';if($uploadModule==='')action_json(['ok'=>false,'error'=>'نوع آپلود نامعتبر است.'],400);action_require_module($db,$uid,$uploadModule,$uploadKind==='project'?'edit':'create');
    $path = (string)($meta['path'] ?? '');
    if ($path === '' || !is_file($path)) action_json(['ok'=>false,'error'=>'فایل موقت آپلود پیدا نشد.'], 404);

    if ($action === 'upload_chunk') {
        $offset = max(0, (int)($data['offset'] ?? 0));
        $encoded = (string)($data['data'] ?? '');
        if ($encoded === '' || strlen($encoded) > 720000) {
            action_json(['ok'=>false,'error'=>'اندازه قطعه آپلود نامعتبر است.'], 400);
        }

        // URL-safe base64 avoids +, / and padding in form-urlencoded bodies,
        // reducing both WAF false positives and percent-encoding overhead.
        $encoded = strtr($encoded, '-_', '+/');
        $pad = strlen($encoded) % 4;
        if ($pad) $encoded .= str_repeat('=', 4 - $pad);
        $chunk = base64_decode($encoded, true);
        if ($chunk === false) action_json(['ok'=>false,'error'=>'قطعه فایل قابل رمزگشایی نیست.'], 400);
        $len = strlen($chunk);
        if ($len <= 0 || $len > 524288) action_json(['ok'=>false,'error'=>'اندازه قطعه آپلود نامعتبر است.'], 400);

        // Hold one lock across offset validation and append. FILE_APPEND|LOCK_EX
        // alone only locks the write itself, so simultaneous retries could both
        // validate the same old size and append a chunk twice.
        $fh = @fopen($path, 'c+b');
        if (!is_resource($fh) || !@flock($fh, LOCK_EX)) {
            if (is_resource($fh)) fclose($fh);
            action_json(['ok'=>false,'error'=>'قفل فایل موقت آپلود ممکن نشد.'], 500);
        }
        $stat = fstat($fh);
        $current = max(0, (int)($stat['size'] ?? 0));

        // Idempotent retries: if the server wrote a chunk but the browser lost
        // the response, sending the same offset again must not duplicate bytes.
        if ($offset < $current) {
            if (($offset + $len) <= $current) {
                $_SESSION['chunk_uploads'][$id]['received'] = $current;
                @flock($fh, LOCK_UN);
                fclose($fh);
                action_json(['ok'=>true,'received'=>$current,'total'=>(int)$meta['size'],'duplicate'=>true]);
            }
            @flock($fh, LOCK_UN);
            fclose($fh);
            action_json([
                'ok'=>false,
                'error'=>'بخشی از قطعه قبلاً رسیده است؛ ادامه از موقعیت درست انجام می‌شود.',
                'expected_offset'=>$current
            ], 409);
        }
        if ($offset > $current) {
            @flock($fh, LOCK_UN);
            fclose($fh);
            action_json([
                'ok'=>false,
                'error'=>'ترتیب قطعه‌های فایل به‌هم خورده است.',
                'expected_offset'=>$current
            ], 409);
        }

        $newTotal = $current + $len;
        if ($newTotal > (int)$meta['size']) {
            @flock($fh, LOCK_UN);
            fclose($fh);
            action_json(['ok'=>false,'error'=>'حجم داده دریافتی از فایل اصلی بیشتر شده است.'], 400);
        }
        $writeOk = fseek($fh, 0, SEEK_END) === 0;
        $written = $writeOk ? fwrite($fh, $chunk) : false;
        $writeOk = $written === $len && fflush($fh);
        if (!$writeOk) {
            // Keep the next retry on a known boundary after a short/failed write.
            @ftruncate($fh, $current);
            @fflush($fh);
        }
        @flock($fh, LOCK_UN);
        fclose($fh);
        if (!$writeOk) action_json(['ok'=>false,'error'=>'نوشتن قطعه فایل روی دیسک سرور ناموفق بود.'], 500);
        $_SESSION['chunk_uploads'][$id]['received'] = $newTotal;
        action_json(['ok'=>true,'received'=>$newTotal,'total'=>(int)$meta['size']]);
    }

    if ($action === 'upload_cancel') {
        @unlink($path);
        unset($_SESSION['chunk_uploads'][$id]);
        action_json(['ok'=>true]);
    }

    if ($action === 'upload_finalize') {
        if ((int)$meta['received'] !== (int)$meta['size'] || (int)@filesize($path) !== (int)$meta['size']) {
            action_json(['ok'=>false,'error'=>'فایل کامل به سرور نرسیده است؛ دوباره تلاش کن.'], 409);
        }
        $kind = (string)$meta['kind'];
        $fields = is_array($meta['fields'] ?? null) ? $meta['fields'] : [];
        try {
            if ($kind === 'project') {
                $projectId = (int)($fields['project_id'] ?? 0);
                if (!owned_row($db, 'projects', $projectId, $uid)) throw new RuntimeException('پروژه دیگر در دسترس نیست.');
                $info=validate_managed_upload($path,(string)$meta['filename']);
                $dir = ensure_upload_dir($config);
                $stored = bin2hex(random_bytes(18)) . '.' . $info['ext'];
                $dest = $dir . DIRECTORY_SEPARATOR . $stored;
                if (!@rename($path, $dest)) {
                    if (!@copy($path, $dest) || !@unlink($path)) throw new RuntimeException('انتقال فایل نهایی به پوشه پروژه انجام نشد.');
                }
                @chmod($dest, 0600);
                $db->beginTransaction();
                try {
                    $db->prepare('INSERT INTO project_files(project_id,original_name,stored_name,file_size,file_ext,mime_type,version_label,note,created_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([
                        $projectId,(string)$meta['filename'],$stored,(int)$meta['size'],$info['ext'],$info['mime'],trim((string)($fields['version_label']??'')),trim((string)($fields['file_note']??'')),now()
                    ]);
                    $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$projectId]);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    @unlink($dest);
                    throw $e;
                }
                unset($_SESSION['chunk_uploads'][$id]);
                flash('فایل پروژه با موفقیت ثبت شد ('.format_bytes((int)$meta['size']).').');
                action_json(['ok'=>true,'redirect'=>url('project',['id'=>$projectId])]);
            }

            if ($kind === 'library') {
                db_begin_write_transaction($db);work_quota_check($db,$config,$uid,(int)$meta['size']);
                $info=validate_managed_upload($path,(string)$meta['filename']);
                $dir=ensure_upload_dir($config);$stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;
                if(!@rename($path,$dest)){if(!@copy($path,$dest)||!@unlink($path))throw new RuntimeException('انتقال فایل به فضای امن انجام نشد.');}
                @chmod($dest,0600);
                try{$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,(string)$meta['filename'],$stored,(int)$meta['size'],$info['ext'],$info['mime'],trim((string)($fields['file_note']??'')),now(),now()]);}
                catch(Throwable $e){@unlink($dest);throw $e;}
                $db->commit();unset($_SESSION['chunk_uploads'][$id]);flash('فایل به «فایل‌های من» اضافه شد.');action_json(['ok'=>true,'redirect'=>url('files')]);
            }

            $contents = (string)@file_get_contents($path);
            if ($contents === '') throw new RuntimeException('فایل Bookmark قابل خواندن نیست.');
            $parsed = parse_bookmark_file($contents, (string)$meta['filename']);
            $analysisOnly = (($fields['import_mode'] ?? 'import') === 'analyze');
            $report = import_bookmark_items($db,$uid,$parsed['items'],$parsed['source'],[
                'preserve_folders'=>!empty($fields['preserve_folders']),
                'folder_prefix'=>trim((string)($fields['folder_prefix']??'')),
                'clean_tracking'=>!empty($fields['clean_tracking']),
                'auto_classify'=>!empty($fields['auto_classify']),
                'analysis_only'=>$analysisOnly,
            ]);
            $_SESSION['import_report'] = $report;
            unset($_SESSION['chunk_uploads'][$id]);
            @unlink($path);
            if ($analysisOnly) flash('تحلیل فایل انجام شد؛ چیزی وارد نشد.');
            else flash($report['new'].' پیوند جدید وارد شد؛ '.$report['duplicates'].' مورد تکراری رد شد و '.$report['tracking_cleaned'].' URL پاک‌سازی شد.');
            action_json(['ok'=>true,'redirect'=>url('links')]);
        } catch (Throwable $e) {
            if($db->inTransaction())$db->rollBack();
            @unlink($path);
            unset($_SESSION['chunk_uploads'][$id]);
            mininote_log_event($config,'error','Bookmark file processing failed',['detail'=>$e->getMessage()]);
            action_json(['ok'=>false,'error'=>'پردازش فایل ناموفق بود. کد پیگیری: '.mininote_request_id()], 500);
        }
    }

    action_json(['ok'=>false,'error'=>'عملیات آپلود نامعتبر است.'], 400);
}

action_json(['ok'=>false,'error'=>'عملیات نامعتبر است.'], 400);

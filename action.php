<?php
require __DIR__ . '/app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function action_json(array $data, int $status = 200): never
{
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

// Smart bookmark metadata preview. Values are suggestions only; the user can edit everything before saving.
if ($action === 'link_metadata') {
    $url=normalize_http_url((string)($data['url']??''));
    if($url==='') action_json(['ok'=>false,'error'=>'آدرس معتبر وارد کن.'],400);
    $meta=fetch_link_metadata($url,8);
    if(empty($meta['ok'])) action_json(['ok'=>false,'error'=>(string)($meta['error']??'دریافت اطلاعات سایت ناموفق بود.')],422);
    $norm=normalized_link_url((string)($meta['url']??$url));
    $dup=$db->prepare('SELECT id,title FROM links WHERE user_id=? AND normalized_url=? LIMIT 1');$dup->execute([$uid,$norm]);$dupRow=$dup->fetch();
    $meta['duplicate_id']=$dupRow?(int)$dupRow['id']:0;$meta['duplicate_title']=$dupRow?(string)$dupRow['title']:'';
    action_json($meta);
}

// Shared, reliable mobile reorder: swap one item with its previous/next sibling.
if ($action === 'move_item') {
    $type=(string)($data['type']??'');$id=(int)($data['id']??0);$direction=(string)($data['direction']??'');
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
    $ids = array_values(array_filter(array_map('intval', $data['ids'])));
    $map = [
        'checklist'=>['table'=>'checklist_items','ownerSql'=>'SELECT ci.id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?'],
        'project'=>['table'=>'project_stages','ownerSql'=>'SELECT ps.id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=? AND p.user_id=?'],
        'template'=>['table'=>'workflow_template_stages','ownerSql'=>'SELECT s.id FROM workflow_template_stages s JOIN workflow_templates t ON t.id=s.template_id WHERE s.id=? AND t.user_id=?'],
    ];
    if (!isset($map[$type])) action_json(['ok'=>false,'error'=>'نوع مرتب‌سازی نامعتبر است.'], 400);
    $cfg = $map[$type];
    $db->beginTransaction();
    try {
        $own = $db->prepare($cfg['ownerSql']);
        $upd = $db->prepare('UPDATE '.$cfg['table'].' SET position=? WHERE id=?');
        $parentMap=['checklist'=>['table'=>'checklist_items','col'=>'parent_item_id'],'project'=>['table'=>'project_stages','col'=>'parent_stage_id'],'template'=>['table'=>'workflow_template_stages','col'=>'parent_stage_id']];
        $expectedParent=null;$pq=null;if($ids&&isset($parentMap[$type])){$pm=$parentMap[$type];$pq=$db->prepare('SELECT COALESCE('.$pm['col'].',0) FROM '.$pm['table'].' WHERE id=?');$pq->execute([$ids[0]]);$expectedParent=(int)$pq->fetchColumn();}
        foreach ($ids as $pos=>$id) {
            $own->execute([$id,$uid]);
            if (!$own->fetchColumn()) throw new RuntimeException('forbidden');
            if($pq&&$expectedParent!==null){$pq->execute([$id]);if((int)$pq->fetchColumn()!==$expectedParent)continue;}
            $upd->execute([$pos,$id]);
        }
        $db->commit();if($type==='checklist'&&$ids){$q=$db->prepare('SELECT checklist_id FROM checklist_items WHERE id=?');$q->execute([$ids[0]]);$cid=(int)$q->fetchColumn();if($cid)sync_checklist_applications($db,$cid);}if($type==='template'&&$ids){$q=$db->prepare('SELECT template_id FROM workflow_template_stages WHERE id=?');$q->execute([$ids[0]]);$tid=(int)$q->fetchColumn();if($tid)sync_template_applications($db,$tid);}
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
        $kind = (string)($data['kind'] ?? '');
        $filename = safe_filename((string)($data['filename'] ?? ''));
        $size = max(0, (int)($data['size'] ?? 0));
        $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
        if (!in_array($kind, ['project','library','bookmarks'], true)) action_json(['ok'=>false,'error'=>'نوع آپلود نامعتبر است.'], 400);
        if ($filename === '' || $size <= 0) action_json(['ok'=>false,'error'=>'فایل معتبر انتخاب نشده است.'], 400);

        if ($kind === 'project') {
            $projectId = (int)($fields['project_id'] ?? 0);
            if (!$projectId || !owned_row($db, 'projects', $projectId, $uid)) action_json(['ok'=>false,'error'=>'پروژه معتبر نیست.'], 403);
            $max = max(1, (int)($config['max_project_file_mb'] ?? $config['max_project_zip_mb'] ?? 100)) * 1024 * 1024;
            $ext=strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if($ext==='' || in_array($ext,blocked_upload_extensions(),true) || !in_array($ext,allowed_upload_extensions(),true)) action_json(['ok'=>false,'error'=>'این نوع فایل برای پروژه مجاز نیست.'],400);
        } elseif($kind === 'library') {
            $max=max(1,(int)($config['max_library_file_mb']??100))*1024*1024;
            $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
            if($ext==='' || in_array($ext,blocked_upload_extensions(),true) || !in_array($ext,allowed_upload_extensions(),true)) action_json(['ok'=>false,'error'=>'این نوع فایل در «فایل‌های من» مجاز نیست.'],400);
        } else {
            $max = max(1, (int)($config['max_bookmarks_file_mb'] ?? 16)) * 1024 * 1024;
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!in_array($ext, ['json','html','htm'], true)) action_json(['ok'=>false,'error'=>'فایل Bookmark باید JSON یا HTML باشد.'], 400);
        }
        if ($size > $max) action_json(['ok'=>false,'error'=>'حجم فایل از سقف برنامه ('.format_bytes($max).') بیشتر است.'], 413);

        $id = bin2hex(random_bytes(20));
        $path = $chunkDir . '/' . $id . '.part';
        $fh = @fopen($path, 'xb');
        if (!$fh) action_json(['ok'=>false,'error'=>'فایل موقت آپلود روی سرور ساخته نشد.'], 500);
        fclose($fh);
        @chmod($path, 0600);
        $_SESSION['chunk_uploads'][$id] = [
            'uid'=>$uid,'kind'=>$kind,'filename'=>$filename,'size'=>$size,'received'=>0,
            'fields'=>$fields,'created'=>time(),'path'=>$path,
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

        clearstatcache(true, $path);
        $current = (int)@filesize($path);
        if ($current < 0) $current = 0;

        // Idempotent retries: if the server wrote a chunk but the browser lost
        // the response, sending the same offset again must not duplicate bytes.
        if ($offset < $current) {
            if (($offset + $len) <= $current) {
                $_SESSION['chunk_uploads'][$id]['received'] = $current;
                action_json(['ok'=>true,'received'=>$current,'total'=>(int)$meta['size'],'duplicate'=>true]);
            }
            action_json([
                'ok'=>false,
                'error'=>'بخشی از قطعه قبلاً رسیده است؛ ادامه از موقعیت درست انجام می‌شود.',
                'expected_offset'=>$current
            ], 409);
        }
        if ($offset > $current) {
            action_json([
                'ok'=>false,
                'error'=>'ترتیب قطعه‌های فایل به‌هم خورده است.',
                'expected_offset'=>$current
            ], 409);
        }

        $newTotal = $current + $len;
        if ($newTotal > (int)$meta['size']) action_json(['ok'=>false,'error'=>'حجم داده دریافتی از فایل اصلی بیشتر شده است.'], 400);
        $written = @file_put_contents($path, $chunk, FILE_APPEND | LOCK_EX);
        if ($written !== $len) action_json(['ok'=>false,'error'=>'نوشتن قطعه فایل روی دیسک سرور ناموفق بود.'], 500);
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
                $info=validate_managed_upload($path,(string)$meta['filename']);
                $dir=ensure_upload_dir($config);$stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;
                if(!@rename($path,$dest)){if(!@copy($path,$dest)||!@unlink($path))throw new RuntimeException('انتقال فایل به فضای امن انجام نشد.');}
                @chmod($dest,0600);
                try{$db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,(string)$meta['filename'],$stored,(int)$meta['size'],$info['ext'],$info['mime'],trim((string)($fields['file_note']??'')),now(),now()]);}
                catch(Throwable $e){@unlink($dest);throw $e;}
                unset($_SESSION['chunk_uploads'][$id]);flash('فایل به «فایل‌های من» اضافه شد.');action_json(['ok'=>true,'redirect'=>url('files')]);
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
            @unlink($path);
            unset($_SESSION['chunk_uploads'][$id]);
            action_json(['ok'=>false,'error'=>'پردازش فایل ناموفق بود: '.$e->getMessage()], 500);
        }
    }

    action_json(['ok'=>false,'error'=>'عملیات آپلود نامعتبر است.'], 400);
}

action_json(['ok'=>false,'error'=>'عملیات نامعتبر است.'], 400);

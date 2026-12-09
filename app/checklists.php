<?php

function checklist_item_revision(array $item): string
{
    return hash('sha256',json_encode([
        (string)($item['content']??''),(string)($item['description']??''),
        (string)($item['link_url']??''),(string)($item['reminder_at']??''),
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}

function checklist_add_item(PDO $db,int $uid,int $listId,int $parentId,array $input): int
{
     $ownTransaction=!$db->inTransaction();if($ownTransaction)db_begin_write_transaction($db);
    try{
        if(!owned_row($db,'checklists',$listId,$uid))throw new InvalidArgumentException('چک‌لیست پیدا نشد.');
        $content=trim((string)($input['content']??''));
        if($content===''||text_len($content)>500||!preg_match('//u',$content)||str_contains($content,"\0"))throw new InvalidArgumentException('عنوان باید بین ۱ تا ۵۰۰ نویسه باشد.');
        $rawUrl=trim((string)($input['link_url']??''));$url=normalize_http_url($rawUrl);
        if($rawUrl!==''&&$url==='')throw new InvalidArgumentException('پیوند معتبر http یا https وارد کن.');
        $description=trim((string)($input['description']??''));
        if(text_len($description)>10000||!preg_match('//u',$description))throw new InvalidArgumentException('توضیح معتبر و حداکثر ۱۰۰۰۰ نویسه وارد کن.');
        $ancestor=$parentId;$seen=[];
        while($ancestor>0){
            if(isset($seen[$ancestor])||count($seen)>=8)throw new InvalidArgumentException('حداکثر ۸ سطح زیرشاخه قابل ایجاد است.');
            $seen[$ancestor]=true;
            $p=$db->prepare('SELECT parent_item_id FROM checklist_items WHERE id=? AND checklist_id=?');$p->execute([$ancestor,$listId]);$row=$p->fetch();
            if(!$row)throw new InvalidArgumentException('زیرشاخه باید به یکی از موارد همین چک‌لیست متصل شود.');
            $ancestor=(int)($row['parent_item_id']??0);
        }
        professional_snapshot_entity($db,$uid,'checklist',$listId);
        $p=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM checklist_items WHERE checklist_id=? AND COALESCE(parent_item_id,0)=?');$p->execute([$listId,$parentId]);$position=(int)$p->fetchColumn();
        $ts=now();$db->prepare('INSERT INTO checklist_items(checklist_id,parent_item_id,content,description,link_url,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$listId,$parentId?:null,$content,$description,$url,$position,$ts,$ts]);
        $id=(int)$db->lastInsertId();if($parentId)recalc_checklist_item_completion($db,$parentId);
        sync_checklist_completion($db,$listId);sync_checklist_applications($db,$listId);
        if($ownTransaction)$db->commit();return $id;
    }catch(Throwable $e){if($ownTransaction&&$db->inTransaction())$db->rollBack();throw $e;}
}

function checklist_update_item(PDO $db,int $uid,int $itemId,array $input): array
{
    db_begin_write_transaction($db);
    try{
        $q=$db->prepare('SELECT ci.*,c.user_id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?');
        $q->execute([$itemId,$uid]);$item=$q->fetch();
        if(!$item)throw new InvalidArgumentException('مورد چک‌لیست پیدا نشد یا دسترسی مجاز نیست.');
        $expected=(string)($input['expected_revision']??'');
        if($expected==='')throw new InvalidArgumentException('شناسه نسخه مورد ارسال نشده است؛ صفحه را تازه‌سازی کن.');
        if(!hash_equals(checklist_item_revision($item),$expected))throw new RuntimeException('این مورد در پنجره یا دستگاه دیگری تغییر کرده است؛ صفحه را تازه‌سازی کن.',409);
        $content=trim((string)($input['content']??''));
        if($content===''||text_len($content)>500||!preg_match('//u',$content)||str_contains($content,"\0"))throw new InvalidArgumentException('عنوان باید بین ۱ تا ۵۰۰ نویسه باشد.');
        $description=trim((string)($input['description']??$item['description']));
        if(text_len($description)>10000||!preg_match('//u',$description)||str_contains($description,"\0"))throw new InvalidArgumentException('توضیح باید متن معتبر و حداکثر ۱۰۰۰۰ نویسه باشد.');
        $rawUrl=trim((string)($input['link_url']??$item['link_url']));
        $linkUrl=normalize_http_url($rawUrl);
        if($rawUrl!==''&&$linkUrl==='')throw new InvalidArgumentException('پیوند معتبر http یا https وارد کن.');
        $reminderAt=$item['reminder_at'];
        if(array_key_exists('reminder_date',$input)){
            $rawDate=trim((string)$input['reminder_date']);$rawTime=trim((string)($input['reminder_time']??''));
            $reminderAt=normalize_reminder_at($rawDate,$rawTime);
            if($rawDate!==''&&$reminderAt===null)throw new InvalidArgumentException('تاریخ یادآوری معتبر نیست.');
            $time=strtr($rawTime,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
            if($rawTime!==''&&($rawDate===''||!preg_match('/^(?:[01]?\d|2[0-3]):[0-5]\d$/',$time)))throw new InvalidArgumentException('تاریخ و ساعت یادآوری را کامل و معتبر وارد کن.');
        }
        professional_snapshot_entity($db,$uid,'checklist',(int)$item['checklist_id']);
        $ts=now();
        $db->prepare('UPDATE checklist_items SET content=?,description=?,link_url=?,reminder_at=?,updated_at=? WHERE id=?')->execute([$content,$description,$linkUrl,$reminderAt,$ts,$itemId]);
        $db->prepare('UPDATE checklists SET updated_at=? WHERE id=?')->execute([$ts,(int)$item['checklist_id']]);
        sync_checklist_item_to_project_items($db,$itemId);
        $q->execute([$itemId,$uid]);$saved=$q->fetch();
        $db->commit();return $saved;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function checklist_ui_state(PDO $db,int $uid,int $listId): array
{
    $list=owned_row($db,'checklists',$listId,$uid);if(!$list)return [];
    [$done,$total,$pct]=checklist_progress($db,$listId);
    $q=$db->prepare('SELECT id,is_done,completed_at FROM checklist_items WHERE checklist_id=?');$q->execute([$listId]);$items=[];
    foreach($q as $item)$items[]=['id'=>(int)$item['id'],'done'=>(bool)$item['is_done'],'completed_label'=>$item['completed_at']?fa_digits(fa_date($item['completed_at'])):'—'];
    return ['id'=>$listId,'percent'=>$pct,'summary'=>fa_digits($done).' از '.fa_digits($total).' مورد انجام شده — '.fa_digits($pct).'٪',
        'percent_label'=>fa_digits($pct).'٪ انجام شده','completed_label'=>$list['completed_at']?fa_digits(fa_date($list['completed_at'])):'هنوز انجام نشده','items'=>$items];
}

function render_checklist_inline_editor(array $item): string
{
    $id=(int)$item['id'];
    $h='<form method="post" class="checklist-inline-form" data-inline-checklist>'.csrf_field().
        '<input type="hidden" name="action" value="edit_checklist_item"><input type="hidden" name="item_id" value="'.$id.'">'.
        '<input type="hidden" name="expected_revision" value="'.e(checklist_item_revision($item)).'">'.
        '<div class="checklist-title-line"><input class="task-title-input" name="content" value="'.e($item['content']).'" aria-label="عنوان مورد چک‌لیست" maxlength="500" required>'.
        '<button type="button" class="btn mini" data-inline-start aria-label="ویرایش عنوان مورد">✎ ویرایش</button>'.
        '<button type="button" class="btn mini copy-direct" data-copy-value="'.e($item['content']).'">⧉ کپی</button></div>'.
        '<div class="checklist-inline-actions" data-inline-actions><button class="btn mini primary" type="submit">ذخیره</button><button class="btn mini ghost" type="reset" data-inline-cancel>لغو</button></div>'.
        '<details class="checklist-inline-fields" data-inline-fields><summary>توضیح، پیوند و یادآوری</summary><div class="stack">'.
        '<label>توضیح<textarea name="description" rows="2" maxlength="10000">'.e($item['description']??'').'</textarea></label>'.
        '<label>پیوند<input name="link_url" type="url" value="'.e($item['link_url']??'').'"></label>'.
        '<div class="reminder-fields"><label>یادآوری<input name="reminder_date" data-jalali-date value="'.e(jalali_date_only($item['reminder_at']??'')).'"></label>'.
        '<label>ساعت<input type="time" name="reminder_time" value="'.e(!empty($item['reminder_at'])?date('H:i',strtotime($item['reminder_at'])):'').'"></label></div></div></details>'.
        '<p class="inline-edit-status" data-inline-status role="status" aria-live="polite"></p></form>';
    return $h;
}

function render_checklist_item_row(PDO $db,int $uid,int $listId,array $item): string
{
    $id=(int)$item['id'];$parent=(int)($item['parent_item_id']??0);$done=!empty($item['is_done']);
    $h='<div class="task-row task-row-editable '.($done?'done':'').'" draggable="true" data-id="'.$id.'" data-parent-id="'.$parent.'" style="--check-depth:'.(int)($item['_stage_depth']??0).'">'.
        '<span class="checklist-tree-no">'.fa_digits((string)($item['_stage_number']??'1')).'</span><span class="drag" aria-label="جابه‌جایی">⋮⋮</span>'.
        '<form method="post" data-item-toggle>'.csrf_field().'<input type="hidden" name="action" value="toggle_checklist_item"><input type="hidden" name="item_id" value="'.$id.'">'.
        '<button class="check-btn compact-check" aria-label="تغییر وضعیت انجام" aria-pressed="'.($done?'true':'false').'">'.($done?'✓':'').'</button></form>'.
        '<div class="editable-item-main">'.render_checklist_inline_editor($item).
        (function_exists('favorite_task_badges')?favorite_task_badges($db,$uid,'checklist',$id):'').
        '<div class="item-dates"><span>ثبت '.e(fa_digits(fa_date($item['created_at']))).'</span><span>انجام <span data-item-completed>'.e($item['completed_at']?fa_digits(fa_date($item['completed_at'])):'—').'</span></span>'.
        '<span data-item-reminder '.(empty($item['reminder_at'])?'hidden':'').'>یادآوری '.e($item['reminder_at']?reminder_display($item['reminder_at']):'').'</span></div>'.
        '<p class="stage-display-description" data-item-description '.(empty($item['description'])?'hidden':'').'>'.e($item['description']??'').'</p>'.
        '<a class="inline-resource-link" data-item-link href="'.e(normalize_http_url($item['link_url']??'')).'" target="_blank" rel="noopener noreferrer" '.(empty($item['link_url'])?'hidden':'').'>↗ '.e($item['link_url']??'').'</a>'.
        render_entity_media_manager($db,$uid,'checklist_item',$id).
        '<details class="inline-editor-details checklist-child-add"><summary>＋ افزودن زیرشاخه</summary><form method="post" class="inline-editor-form">'.csrf_field().
        '<input type="hidden" name="action" value="add_checklist_item"><input type="hidden" name="checklist_id" value="'.$listId.'"><input type="hidden" name="parent_item_id" value="'.$id.'">'.
        '<label>متن زیرشاخه<input name="content" maxlength="500" required></label><label>توضیح<textarea name="description" rows="2"></textarea></label><label>پیوند<input type="url" name="link_url"></label><button class="btn mini primary">افزودن زیرشاخه</button></form></details></div>'.
        '<form method="post" data-confirm="این مورد و زیرشاخه‌های آن حذف شوند؟">'.csrf_field().
        '<input type="hidden" name="action" value="delete_checklist_item"><input type="hidden" name="item_id" value="'.$id.'"><button class="icon-btn danger-text" aria-label="حذف مورد و زیرشاخه‌ها">×</button></form></div>';
    return $h;
}

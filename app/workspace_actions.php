<?php
function workspace_add_manual_stage(PDO $db,int $uid,array $data): int {
    if(!module_user_can($db,$uid,'projects','edit'))throw new InvalidArgumentException('دسترسی ویرایش پروژه لازم است.');$project=(int)($data['project_id']??0);$parent=(int)($data['parent_stage_id']??0);$title=favorite_text($data,'title',300);$description=favorite_text($data,'description',10000);$url=favorite_text($data,'link_url',2000);if($title===''||($url!==''&&normalize_http_url($url)===''))throw new InvalidArgumentException('عنوان و پیوند معتبر لازم است.');$weight=filter_var($data['weight']??1,FILTER_VALIDATE_FLOAT);if($weight===false||$weight<.1||$weight>100)throw new InvalidArgumentException('وزن معتبر نیست.');
     $ownTransaction=!$db->inTransaction();if($ownTransaction)db_begin_write_transaction($db);try{
        if(!owned_row($db,'projects',$project,$uid))throw new InvalidArgumentException('پروژه در دسترس نیست.');if($parent){$q=$db->prepare('SELECT id FROM project_stages WHERE id=? AND project_id=?');$q->execute([$parent,$project]);if(!$q->fetchColumn())throw new InvalidArgumentException('مرحلهٔ والد معتبر نیست.');}
        professional_snapshot_entity($db,$uid,'project',$project);$q=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stages WHERE project_id=? AND COALESCE(parent_stage_id,0)=?');$q->execute([$project,$parent]);$pos=(int)$q->fetchColumn();
        $db->prepare('INSERT INTO project_stages(project_id,parent_stage_id,title,description,link_url,weight,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$project,$parent?:null,$title,$description,$url,$weight,$pos,now(),now()]);$id=(int)$db->lastInsertId();if($parent)recalc_project_stage_completion($db,$parent);$db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$project]);if($ownTransaction)$db->commit();return $id;
    }catch(Throwable $e){if($ownTransaction&&$db->inTransaction())$db->rollBack();throw $e;}
}
function workspace_api(PDO $db,int $uid,array $config,array $data): void {
    $action=(string)($data['action']??'');if(!in_array($action,['workspace_add','media_panel'],true))return;
    try{
        if($action==='media_panel'){
            $type=favorite_text($data,'type',50);$id=(int)($data['id']??0);$module=module_key_for_entity_type($type);if(!$module||!module_user_can($db,$uid,$module,'view')||!media_entity_owner($db,$type,$id,$uid))action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
            action_json(['ok'=>true,'html'=>render_entity_media_manager_eager($db,$uid,$type,$id)]);
        }
        $kind=(string)($data['kind']??'');
        $module=$kind==='checklist'?'checklists':($kind==='project'?'projects':'');if(!$module||!module_user_can($db,$uid,$module,'edit'))throw new InvalidArgumentException('دسترسی مجاز نیست.');
        $key=favorite_text($data,'request_key',32);if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new InvalidArgumentException('شناسه درخواست معتبر نیست.');$hash=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        db_begin_write_transaction($db);$q=$db->prepare('SELECT payload_hash,response_json FROM workspace_requests WHERE user_id=? AND request_key=?');$q->execute([$uid,$key]);$previous=$q->fetch();if($previous){if(!hash_equals($previous['payload_hash'],$hash))throw new InvalidArgumentException('متن درخواست تغییر کرده؛ ابتدا صفحه را تازه کن.');$out=json_decode($previous['response_json'],true);if($kind==='project')$out['project_state']=project_ui_state($db,$uid,(int)($data['project_id']??0));else $out['checklist_state']=checklist_ui_state($db,$uid,(int)($data['checklist_id']??0));$db->commit();action_json($out);}

        if($kind==='checklist'){
            if(!module_user_can($db,$uid,'checklists','edit'))throw new InvalidArgumentException('دسترسی ویرایش چک‌لیست لازم است.');$list=(int)($data['checklist_id']??0);
            if(action_source_applied_to_project_compatible($db,$list)&&!module_user_can($db,$uid,'projects','edit'))throw new InvalidArgumentException('دسترسی ویرایش پروژه لازم است.');
            foreach(['content','description','link_url'] as $field)$data[$field]=favorite_text($data,$field,$field==='description'?10000:($field==='content'?500:2000));
            $id=checklist_add_item($db,$uid,$list,(int)($data['parent_item_id']??0),$data);workspace_add_response($db,$uid,$key,$hash,['ok'=>true,'id'=>$id,'kind'=>'checklist','checklist_state'=>checklist_ui_state($db,$uid,$list)]);
        }
        if($kind==='project'){$id=workspace_add_manual_stage($db,$uid,$data);workspace_add_response($db,$uid,$key,$hash,['ok'=>true,'id'=>$id,'kind'=>'project','project_state'=>project_ui_state($db,$uid,(int)$data['project_id'])]);}
        throw new InvalidArgumentException('نوع افزودن معتبر نیست.');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$safe=$e instanceof InvalidArgumentException;if(!$safe)mininote_log_event($config,'error','Workspace request failed',['detail'=>$e->getMessage()]);action_json(['ok'=>false,'error'=>$safe?$e->getMessage():'ذخیره انجام نشد؛ دوباره تلاش کن.'],$safe?422:500);}
}

function workspace_add_response(PDO $db,int $uid,string $key,string $hash,array $response): void {
    $db->prepare('INSERT INTO workspace_requests VALUES(?,?,?,?,?)')->execute([$uid,$key,$hash,json_encode(['ok'=>true,'id'=>$response['id'],'kind'=>$response['kind']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),now()]);
    $db->prepare('DELETE FROM workspace_requests WHERE user_id=? AND rowid NOT IN (SELECT rowid FROM workspace_requests WHERE user_id=? ORDER BY rowid DESC LIMIT 500)')->execute([$uid,$uid]);$db->commit();action_json($response);
}

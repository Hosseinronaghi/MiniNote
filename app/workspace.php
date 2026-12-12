<?php
/** One batched completion model used by page rendering and mutation responses. */
function project_completion_metrics(PDO $db,int $projectId): array {
    return project_progress_batch($db,[$projectId])[$projectId];
}
function project_progress_batch(PDO $db,array $ids): array {
    $result=[];
    foreach(array_chunk(array_unique(array_map('intval',$ids)),200) as $chunk){
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        $q=$db->prepare("SELECT project_id,id,parent_stage_id,is_done,weight,completed_at FROM project_stages WHERE project_id IN ($marks)");
        $q->execute($chunk);
        $groups=$requirements=[];
        foreach($q as $r)$groups[$r['project_id']][]=$r;
        foreach(['project_stage_template_items'=>['workflow_template_stages','template_stage_id'],'project_stage_checklist_items'=>['checklist_items','checklist_item_id']] as $table=>[$source,$column]){
            $q=$db->prepare("SELECT i.project_id,i.stage_id,CASE WHEN i.sync_enabled=1 AND s.id IS NOT NULL THEN s.is_done ELSE i.is_done END done FROM $table i LEFT JOIN $source s ON s.id=i.$column WHERE i.project_id IN ($marks)");
            $q->execute($chunk);
            foreach($q as $r)$requirements[$r['project_id']][$r['stage_id']][]=(int)$r['done'];
        }
        foreach($chunk as $id)$result[$id]=project_progress_tree($id,$groups[$id]??[],$requirements[$id]??[]);
    }
    return $result;
}
function project_progress_tree(int $projectId,array $stages,array $requirements): array {
    $rows=$children=[];
    foreach($stages as $r){
        $rows[(int)$r['id']]=$r;
        $children[(int)($r['parent_stage_id']??0)][]=(int)$r['id'];
    }
    $cache=[];$visiting=[];$fraction=function(int $id)use(&$fraction,&$cache,&$visiting,$rows,$children,$requirements):float{
        if(isset($cache[$id]))return $cache[$id];if(isset($visiting[$id])||!isset($rows[$id]))return 0;$visiting[$id]=true;$sum=0;$weight=0;
        foreach($children[$id]??[] as $child){$w=max(.1,(float)$rows[$child]['weight']);$sum+=$w*$fraction($child);$weight+=$w;}
        foreach($requirements[$id]??[] as $done){$sum+=$done;$weight++;}unset($visiting[$id]);return $cache[$id]=$weight>0?$sum/$weight:(float)$rows[$id]['is_done'];
    };
    $sum=0;$weight=0;foreach($children[0]??[] as $id){$w=max(.1,(float)$rows[$id]['weight']);$sum+=$fraction($id)*$w;$weight+=$w;}
    $stages=[];foreach($rows as $id=>$r)$stages[]=['id'=>$id,'done'=>(bool)$r['is_done'],'completed_at'=>$r['completed_at'],'completed_label'=>$r['completed_at']?fa_digits(fa_date($r['completed_at'])):'','percent'=>(int)round($fraction($id)*100)];
    return ['id'=>$projectId,'percent'=>$weight>0?(int)round($sum/$weight*100):0,'done'=>count(array_filter($rows,fn($r)=>(bool)$r['is_done'])),'total'=>count($rows),'stages'=>$stages];
}
function project_ui_state(PDO $db,int $uid,int $projectId): array {
    if(!owned_row($db,'projects',$projectId,$uid))return [];$state=project_completion_metrics($db,$projectId);$state['items']=[];
    foreach(['template'=>['project_stage_template_items','workflow_template_stages','template_stage_id'],'checklist'=>['project_stage_checklist_items','checklist_items','checklist_item_id']] as $kind=>$cfg){[$table,$source,$col]=$cfg;$q=$db->prepare("SELECT i.id,CASE WHEN i.sync_enabled=1 AND s.id IS NOT NULL THEN s.is_done ELSE i.is_done END done,CASE WHEN i.sync_enabled=1 AND s.id IS NOT NULL THEN s.completed_at ELSE i.completed_at END completed_at FROM $table i LEFT JOIN $source s ON s.id=i.$col WHERE i.project_id=?");$q->execute([$projectId]);foreach($q as $r)$state['items'][]=['id'=>(int)$r['id'],'kind'=>'project_'.$kind.'_item','done'=>(bool)$r['done'],'completed_at'=>$r['completed_at'],'completed_label'=>$r['completed_at']?fa_digits(fa_date($r['completed_at'])):''];}return $state;
}
function workspace_update_title(PDO $db,int $uid,array $input): string {
    $kind=favorite_text($input,'kind',40);$id=(int)($input['id']??0);$title=favorite_text($input,'title',300);$expected=favorite_text($input,'expected_title',300);if($title==='')throw new InvalidArgumentException('عنوان خالی نباشد.');
    if(!module_user_can($db,$uid,'projects','edit'))throw new InvalidArgumentException('اجازه ویرایش پروژه را نداری.');
    $map=['project_stage'=>['project_stages','title','id'],'project_checklist_item'=>['project_stage_checklist_items','title','stage_id'],'project_template_item'=>['project_stage_template_items','title','stage_id']];if(!isset($map[$kind]))throw new InvalidArgumentException('نوع معتبر نیست.');[$table,$col,$stageCol]=$map[$kind];
    db_begin_write_transaction($db);try{
        $q=$db->prepare("SELECT i.* FROM $table i JOIN projects p ON p.id=i.project_id WHERE i.id=? AND p.user_id=?");$q->execute([$id,$uid]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('مورد در دسترس نیست.');$project=(int)$r['project_id'];$sourceId=$id;$sourceTable=$table;$sourceCol=$col;
        if($kind==='project_checklist_item'){
            if(!module_user_can($db,$uid,'checklists','edit'))throw new InvalidArgumentException('اجازه ویرایش چک‌لیست را نداری.');
            if($r['sync_enabled']&&$r['checklist_item_id']){$sourceTable='checklist_items';$sourceCol='content';$sourceId=(int)$r['checklist_item_id'];$q=$db->prepare('SELECT c.user_id FROM checklist_items i JOIN checklists c ON c.id=i.checklist_id WHERE i.id=?');$q->execute([$sourceId]);if((int)$q->fetchColumn()!==$uid)throw new InvalidArgumentException('منبع در دسترس نیست.');}
        }
        if($kind==='project_template_item'){
            if(!module_user_can($db,$uid,'templates','edit'))throw new InvalidArgumentException('اجازه ویرایش قالب را نداری.');
            if($r['sync_enabled']&&$r['template_stage_id']){$sourceTable='workflow_template_stages';$sourceId=(int)$r['template_stage_id'];$q=$db->prepare('SELECT t.user_id FROM workflow_template_stages i JOIN workflow_templates t ON t.id=i.template_id WHERE i.id=?');$q->execute([$sourceId]);if((int)$q->fetchColumn()!==$uid)throw new InvalidArgumentException('منبع در دسترس نیست.');}
        }
        professional_snapshot_entity($db,$uid,'project',$project);
        if($sourceTable==='checklist_items'){$ownerQuery=$db->prepare('SELECT checklist_id FROM checklist_items WHERE id=?');$ownerQuery->execute([$sourceId]);$sourceOwner=(int)$ownerQuery->fetchColumn();professional_snapshot_entity($db,$uid,'checklist',$sourceOwner);$db->prepare('UPDATE checklists SET updated_at=? WHERE id=?')->execute([now(),$sourceOwner]);}
        elseif($sourceTable==='workflow_template_stages'){$ownerQuery=$db->prepare('SELECT template_id FROM workflow_template_stages WHERE id=?');$ownerQuery->execute([$sourceId]);$sourceOwner=(int)$ownerQuery->fetchColumn();professional_snapshot_entity($db,$uid,'template',$sourceOwner);$db->prepare('UPDATE workflow_templates SET updated_at=? WHERE id=?')->execute([now(),$sourceOwner]);}
        $q=$db->prepare("UPDATE $sourceTable SET $sourceCol=? WHERE id=? AND $sourceCol=?");$q->execute([$title,$sourceId,$expected]);if(!$q->rowCount())throw new RuntimeException('عنوان تغییر کرده است؛ متن خود را نگه دار و صفحه را تازه کن.',409);
        if($sourceTable==='checklist_items'){$db->prepare('UPDATE checklist_items SET updated_at=? WHERE id=?')->execute([now(),$sourceId]);sync_checklist_item_to_project_items($db,$sourceId);}
        elseif($sourceTable==='workflow_template_stages')sync_template_stage_to_project_items($db,$sourceId);
        $db->prepare('UPDATE projects SET updated_at=? WHERE id=?')->execute([now(),$project]);$db->commit();return $title;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

<?php
require_once __DIR__.'/favorite_library.php';
/** Private favorites and explicit, one-way task connections. */
function favorites_initialize_schema(PDO $db): void {
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS favorites (
 id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,kind TEXT NOT NULL CHECK(kind IN ('movie','tv','book','music','podcast','game','other')),
 title TEXT NOT NULL,original_title TEXT NOT NULL DEFAULT '',status TEXT NOT NULL DEFAULT 'unseen',
 year TEXT NOT NULL DEFAULT '',genres TEXT NOT NULL DEFAULT '',tags TEXT NOT NULL DEFAULT '',poster_url TEXT NOT NULL DEFAULT '',
 summary TEXT NOT NULL DEFAULT '',notes TEXT NOT NULL DEFAULT '',rating INTEGER NOT NULL DEFAULT 0 CHECK(rating BETWEEN 0 AND 10),
 links_json TEXT NOT NULL DEFAULT '[]',details_json TEXT NOT NULL DEFAULT '{}',revision INTEGER NOT NULL DEFAULT 1,
 created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_favorites_owner ON favorites(user_id,kind,status,updated_at DESC,id);
CREATE TABLE IF NOT EXISTS favorite_tasks (
 id INTEGER PRIMARY KEY AUTOINCREMENT,favorite_id INTEGER,link_id INTEGER,checklist_item_id INTEGER UNIQUE,project_stage_id INTEGER UNIQUE,
 complete_status INTEGER NOT NULL DEFAULT 0,handled_at TEXT,created_at TEXT NOT NULL,
 CHECK((checklist_item_id IS NULL)!=(project_stage_id IS NULL)),
 CHECK((favorite_id IS NULL)!=(link_id IS NULL)),
 FOREIGN KEY(link_id) REFERENCES links(id) ON DELETE CASCADE,
 FOREIGN KEY(favorite_id) REFERENCES favorites(id) ON DELETE CASCADE,
 FOREIGN KEY(checklist_item_id) REFERENCES checklist_items(id) ON DELETE CASCADE,
 FOREIGN KEY(project_stage_id) REFERENCES project_stages(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_favorite_tasks_item ON favorite_tasks(favorite_id);
SQL);
    favorite_library_schema($db);
}
function favorite_kinds(): array {return ['movie'=>'فیلم','tv'=>'سریال','book'=>'کتاب','music'=>'موسیقی','podcast'=>'پادکست','game'=>'بازی','other'=>'سایر'];}
function favorite_statuses(string $kind): array {
    return match($kind){'book'=>['unseen'=>'نخوانده‌ام','planned'=>'می‌خواهم بخوانم','active'=>'در حال خواندن','done'=>'خوانده‌ام','abandoned'=>'رها کرده‌ام'],
    'movie','tv'=>['unseen'=>'ندیده‌ام','planned'=>'می‌خواهم ببینم','active'=>'در حال تماشا','done'=>'دیده‌ام','abandoned'=>'رها کرده‌ام'],
    default=>['unseen'=>'شروع نکرده‌ام','planned'=>'در برنامه','active'=>'در حال انجام','done'=>'تمام شده','abandoned'=>'رها کرده‌ام']};
}
function favorite_text(array $input,string $key,int $max=1000): string {
    $v=$input[$key]??'';if(!is_scalar($v))throw new InvalidArgumentException('مقدار فیلد معتبر نیست.');
    $v=trim((string)$v);if(str_contains($v,"\0")||!preg_match('//u',$v))throw new InvalidArgumentException('متن معتبر وارد کن.');if(text_len($v)>$max)throw new InvalidArgumentException('متن فیلد بیش از حد طولانی است.');return $v;
}
function favorite_get(PDO $db,int $uid,int $id): ?array {return favorite_row($db,$uid,$id);}
function favorite_save(PDO $db,int $uid,array $input): int {
    $id=(int)($input['id']??0);$old=$id?favorite_get($db,$uid,$id):null;if($id&&!$old)throw new InvalidArgumentException('مورد پیدا نشد.');
    $kind=favorite_text($input,'kind',20);$title=favorite_text($input,'title',300);$status=favorite_text($input,'status',20);
    if(!isset(favorite_kinds()[$kind])||!isset(favorite_statuses($kind)[$status])||$title==='')throw new InvalidArgumentException('عنوان، نوع و وضعیت معتبر لازم است.');
    $rating=filter_var($input['rating']??0,FILTER_VALIDATE_INT);if($rating===false||$rating<0||$rating>10)throw new InvalidArgumentException('امتیاز باید بین صفر و ده باشد.');
    $poster=favorite_text($input,'poster_url',2000);if($poster!==''&&normalize_http_url($poster)==='')throw new InvalidArgumentException('نشانی تصویر معتبر نیست.');
    $links=[];foreach(preg_split('/\R/',favorite_text($input,'links',12000)) as $url){$url=trim($url);if($url==='')continue;$norm=normalize_http_url($url);if($norm==='')throw new InvalidArgumentException('یکی از پیوندها معتبر نیست.');$links[]=$norm;}if(count($links)>30)throw new InvalidArgumentException('حداکثر سی پیوند مجاز است.');
    $details=[];foreach(['director','cast','author','translator','publisher','isbn','season','episode','page','pages','quotes','tmdb_id','tmdb_rating','imdb_id','started_on','finished_on'] as $key)$details[$key]=favorite_text($input,$key,$key==='quotes'?15000:2000);
    foreach(['season','episode','page','pages'] as $key)if($details[$key]!==''&&(!preg_match('/^\d{1,7}$/D',$details[$key])))throw new InvalidArgumentException('مقدار پیشرفت باید عدد مثبت باشد.');
    foreach(['started_on','finished_on'] as $date){$raw=$details[$date];$details[$date]=normalize_jalali_or_gregorian_date($raw);if($raw!==''&&$details[$date]==='')throw new InvalidArgumentException('تاریخ شروع یا پایان معتبر نیست.');}
    if($details['started_on']!==''&&$details['finished_on']!==''&&$details['started_on']>$details['finished_on'])throw new InvalidArgumentException('تاریخ پایان قبل از شروع است.');
    if((int)$details['pages']>0&&(int)$details['page']>(int)$details['pages'])throw new InvalidArgumentException('صفحه فعلی از تعداد صفحه بیشتر است.');
    $values=[$kind,$title,favorite_text($input,'original_title',300),$status,favorite_text($input,'year',20),favorite_text($input,'genres',500),favorite_text($input,'tags',500),$poster,favorite_text($input,'summary',15000),favorite_text($input,'notes',30000),$rating,json_encode(array_values(array_unique($links)),JSON_UNESCAPED_SLASHES),json_encode($details,JSON_UNESCAPED_UNICODE),now()];
    $ownTransaction=!$db->inTransaction();if($ownTransaction)db_begin_write_transaction($db);try{
        $dupe=!empty($GLOBALS['mininote_library_importing_deleted'])?null:favorite_duplicate($db,$uid,$input,$id);if($dupe)throw new InvalidArgumentException('عنوانی با همین IMDb/TMDB/ISBN موجود است: '.$dupe['title']);
        if($id)favorite_snapshot($db,$uid,$id,'edit');
        if($id){$rev=(int)($input['revision']??0);$q=$db->prepare('UPDATE favorites SET kind=?,title=?,original_title=?,status=?,year=?,genres=?,tags=?,poster_url=?,summary=?,notes=?,rating=?,links_json=?,details_json=?,updated_at=?,revision=revision+1 WHERE id=? AND user_id=? AND revision=?');$q->execute([...$values,$id,$uid,$rev]);if(!$q->rowCount())throw new RuntimeException('این مورد در جای دیگری تغییر کرده؛ پیش‌نویس را کپی کن و صفحه را تازه کن.',409);}
        else{$q=$db->prepare('INSERT INTO favorites(kind,title,original_title,status,year,genres,tags,poster_url,summary,notes,rating,links_json,details_json,updated_at,user_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([...$values,$uid,now()]);$id=(int)$db->lastInsertId();}
        if(array_key_exists('collections',$input))favorite_set_collections($db,$uid,$id,favorite_names(favorite_text($input,'collections',5000)));
        if($ownTransaction)$db->commit();return $id;
    }catch(Throwable $e){if($ownTransaction&&$db->inTransaction())$db->rollBack();throw $e;}
}
function favorite_connect(PDO $db,int $uid,array $input): array {
    $linkSource=isset($input['link_ids']);$sourceModule=$linkSource?'links':'favorites';$ids=$input[$linkSource?'link_ids':'ids']??[];if(!is_array($ids))$ids=[$ids];$ids=array_values(array_unique(array_map('intval',$ids)));if(!$ids||count($ids)>100)throw new InvalidArgumentException('یک تا صد مورد انتخاب کن.');
    $target=(string)($input['target']??'');$owner=(int)($input['target_id']??0);$parent=(int)($input['stage_id']??0);$auto=!$linkSource&&!empty($input['complete_status']);
    $module=$target==='checklist'?'checklists':($target==='project'?'projects':'');
    if(!$module||!module_user_can($db,$uid,$module,'edit')||!module_user_can($db,$uid,$sourceModule,'view')||($auto&&!module_user_can($db,$uid,'favorites','edit')))throw new InvalidArgumentException('دسترسی این عملیات را نداری.');
    db_begin_write_transaction($db);try{
        $table=$target==='checklist'?'checklists':'projects';if(!owned_row($db,$table,$owner,$uid))throw new InvalidArgumentException('مقصد پیدا نشد.');
        if($target==='project'&&$parent){$q=$db->prepare('SELECT id FROM project_stages WHERE id=? AND project_id=?');$q->execute([$parent,$owner]);if(!$q->fetchColumn())throw new InvalidArgumentException('مرحله مقصد معتبر نیست.');}
        if($target==='checklist'&&action_source_applied_to_project_compatible($db,$owner)&&!module_user_can($db,$uid,'projects','edit'))throw new InvalidArgumentException('ویرایش پروژه هم لازم است.');
        foreach($ids as $id){$f=$linkSource?owned_row($db,'links',$id,$uid):favorite_get($db,$uid,$id);if($linkSource&&$f)$f['summary']=$f['description'];if(!$f)throw new InvalidArgumentException('یکی از موارد انتخاب‌شده در دسترس نیست.');
            $sourceColumn=$linkSource?'link_id':'favorite_id';$dupSql=$target==='checklist'?'SELECT 1 FROM favorite_tasks t JOIN checklist_items i ON i.id=t.checklist_item_id WHERE t.favorite_id=? AND i.checklist_id=?':'SELECT 1 FROM favorite_tasks t JOIN project_stages s ON s.id=t.project_stage_id WHERE t.favorite_id=? AND s.project_id=? AND COALESCE(s.parent_stage_id,0)='.(int)$parent;$dup=$db->prepare(str_replace('t.favorite_id','t.'.$sourceColumn,$dupSql));$dup->execute([$id,$owner]);if($dup->fetchColumn())continue;
            $ts=now();$description=$f['summary'];$url=url('favorite',['id'=>$id]);
            if($target==='checklist'){$q=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM checklist_items WHERE checklist_id=? AND parent_item_id IS NULL');$q->execute([$owner]);$pos=(int)$q->fetchColumn();$db->prepare('INSERT INTO checklist_items(checklist_id,content,description,position,created_at,updated_at) VALUES(?,?,?,?,?,?)')->execute([$owner,$f['title'],$description,$pos,$ts,$ts]);}
            else{$q=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM project_stages WHERE project_id=? AND COALESCE(parent_stage_id,0)=?');$q->execute([$owner,$parent]);$pos=(int)$q->fetchColumn();$db->prepare('INSERT INTO project_stages(project_id,parent_stage_id,title,description,position,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$owner,$parent?:null,$f['title'],$description,$pos,$ts,$ts]);}
            $taskId=(int)$db->lastInsertId();$db->prepare('INSERT INTO favorite_tasks(favorite_id,link_id,checklist_item_id,project_stage_id,complete_status,created_at) VALUES(?,?,?,?,?,?)')->execute([$linkSource?null:$id,$linkSource?$id:null,$target==='checklist'?$taskId:null,$target==='project'?$taskId:null,$auto?1:0,$ts]);
        }
        if($target==='checklist'){sync_checklist_completion($db,$owner);sync_checklist_applications($db,$owner);}elseif($parent)recalc_project_stage_completion($db,$parent);
        $db->prepare("UPDATE $table SET updated_at=? WHERE id=?")->execute([now(),$owner]);$db->commit();return [$target,$owner];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function action_source_applied_to_project_compatible(PDO $db,int $id): bool {$q=$db->prepare('SELECT 1 FROM project_stage_checklist_links WHERE checklist_id=? LIMIT 1');$q->execute([$id]);return (bool)$q->fetchColumn();}
function favorites_complete_tasks(PDO $db,string $kind,int $ownerId): void {
    if(!empty($GLOBALS['mininote_library_importing']))return;
    // Only unfinished connections explicitly opted in. Unchecking a task never rewrites personal status.
    $sql=$kind==='checklist'?'SELECT t.id,t.favorite_id FROM favorite_tasks t JOIN checklist_items i ON i.id=t.checklist_item_id WHERE i.checklist_id=? AND i.is_done=1':'SELECT t.id,t.favorite_id FROM favorite_tasks t JOIN project_stages s ON s.id=t.project_stage_id WHERE s.id=? AND s.is_done=1';
    $q=$db->prepare($sql.' AND t.favorite_id IS NOT NULL AND t.complete_status=1 AND t.handled_at IS NULL');$q->execute([$ownerId]);
    foreach($q->fetchAll() as $r){$owner=$db->prepare('SELECT user_id FROM favorites WHERE id=? AND deleted_at IS NULL');$owner->execute([$r['favorite_id']]);$favoriteUid=(int)$owner->fetchColumn();if(!$favoriteUid)continue;favorite_snapshot($db,$favoriteUid,(int)$r['favorite_id'],'task_completion');$db->prepare("UPDATE favorites SET status='done',revision=revision+1,updated_at=? WHERE id=?")->execute([now(),$r['favorite_id']]);$db->prepare('UPDATE favorite_tasks SET handled_at=? WHERE id=?')->execute([now(),$r['id']]);}
}
function favorite_task_badges(PDO $db,int $uid,string $kind,int $id): string {
    static $cache=[];$cacheKey=spl_object_id($db).':'.$uid;
    if(!isset($cache[$cacheKey])){
        $cache[$cacheKey]=[];
        foreach(['favorites'=>['favorites','favorite_id','favorite'],'links'=>['links','link_id','link']] as $module=>$cfg){
            if(!module_user_can($db,$uid,$module,'view'))continue;[$table,$column,$page]=$cfg;
            $extra=$table==='favorites'?',f.deleted_at':'';$q=$db->prepare("SELECT t.checklist_item_id,t.project_stage_id,f.id,f.title$extra FROM favorite_tasks t JOIN $table f ON f.id=t.$column WHERE f.user_id=?");$q->execute([$uid]);
            foreach($q as $r){$k=$r['checklist_item_id']?'checklist':'project';$task=(int)($r['checklist_item_id']?:$r['project_stage_id']);$cache[$cacheKey][$k.':'.$task]='<a class="badge favorite-task-link" href="'.e(url($page,['id'=>$r['id'],'trash'=>!empty($r['deleted_at'])?1:0])).'">علاقه‌مندی: '.e($r['title']).'</a>';}
        }
    }
    return $cache[$cacheKey][$kind.':'.$id]??'';
}
function favorite_post(PDO $db,int $uid,array $config,string $action): void {
    if(!str_starts_with($action,'favorite_'))return;
    $ability=match($action){'favorite_restore','favorite_history_restore','favorite_progress','favorite_season','favorite_episode','favorite_bulk'=>'edit','favorite_import'=>'create','favorite_save'=>(int)($_POST['id']??0)>0?'edit':'create','favorite_delete'=>'delete',default=>'view'};
    if(!module_user_can($db,$uid,isset($_POST['link_ids'])&&$action==='favorite_connect'?'links':'favorites',$ability)){flash('اجازه انجام این عملیات را نداری.','error');redirect(url('favorites'));}
    $back=url('favorites');
    try{
        if($action==='favorite_save'){$id=favorite_save($db,$uid,$_POST);flash('ذخیره شد.');redirect(url('favorite',['id'=>$id]));}
        if($action==='favorite_delete'){favorite_mutate($db,$uid,$_POST,'trash');flash('به سطل زباله منتقل شد؛ قابل بازگردانی است.');redirect($back);}
        if($action==='favorite_restore'){favorite_mutate($db,$uid,$_POST,'restore');flash('بازگردانی شد.');redirect(url('favorite',['id'=>(int)$_POST['id']]));}
        if(in_array($action,['favorite_history_restore','favorite_progress'],true)){$id=favorite_mutate($db,$uid,$_POST,$action==='favorite_progress'?'progress':'history');flash('ذخیره شد.');redirect(url('favorite',['id'=>$id]));}
        if(in_array($action,['favorite_season','favorite_episode'],true)){$id=$action==='favorite_season'?favorite_season_save($db,$uid,$_POST):favorite_episode_toggle($db,$uid,$_POST);flash('پیشرفت ذخیره شد.');redirect(url('favorite',['id'=>$id]));}
        if($action==='favorite_bulk'){$count=favorite_bulk($db,$uid,$_POST);flash('تعداد موارد به‌روزشده: '.fa_digits($count));redirect($back);}
        if($action==='favorite_import'){favorite_import_post($db,$uid,$config);}
        if($action==='favorite_connect'){[$target,$id]=favorite_connect($db,$uid,$_POST);flash('موارد انتخاب‌شده به مقصد اضافه شدند.');redirect(url($target,['id'=>$id]));}
        throw new InvalidArgumentException('عملیات ناشناخته است.');
    }catch(Throwable $e){
        if($action==='favorite_save'){$_SESSION['favorite_draft']=$_POST;$back=url('favorite',['id'=>(int)($_POST['id']??0),'draft'=>1]);}
        $safe=$e instanceof InvalidArgumentException||$e->getCode()===409; if(!$safe)mininote_log_event($config,'error','Favorite operation failed',['detail'=>$e->getMessage()]);flash($safe?$e->getMessage():'ذخیره انجام نشد؛ دوباره تلاش کن.','error');redirect($back);
    }
}

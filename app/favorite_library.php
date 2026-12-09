<?php
/** Schema 180: recoverable personal library, history, collections and progress. */
function favorite_library_schema(PDO $db): void {
    sqlite_add_column($db,'favorites','deleted_at TEXT NULL');
    foreach(['favorites','projects','checklists','links','project_stages','checklist_items'] as $table){
        sqlite_add_column($db,$table,"library_key TEXT NOT NULL DEFAULT ''");
        $db->exec("UPDATE $table SET library_key=lower(hex(randomblob(16))) WHERE library_key=''");
        $db->exec("CREATE TRIGGER IF NOT EXISTS {$table}_library_key AFTER INSERT ON $table WHEN NEW.library_key='' BEGIN UPDATE $table SET library_key=lower(hex(randomblob(16))) WHERE id=NEW.id; END");
        $owner=in_array($table,['project_stages','checklist_items'],true)?($table==='project_stages'?'project_id':'checklist_id'):'user_id';
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_{$table}_library_key ON $table($owner,library_key) WHERE library_key<>''");
    }
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS favorite_history(id INTEGER PRIMARY KEY AUTOINCREMENT,favorite_id INTEGER NOT NULL,user_id INTEGER NOT NULL,reason TEXT NOT NULL,snapshot_json TEXT NOT NULL,created_at TEXT NOT NULL,FOREIGN KEY(favorite_id) REFERENCES favorites(id) ON DELETE CASCADE,FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE);
CREATE INDEX IF NOT EXISTS idx_favorite_history ON favorite_history(favorite_id,id DESC);
CREATE TABLE IF NOT EXISTS favorite_collections(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,name TEXT NOT NULL,created_at TEXT NOT NULL,UNIQUE(user_id,name),FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS favorite_collection_items(collection_id INTEGER NOT NULL,favorite_id INTEGER NOT NULL,PRIMARY KEY(collection_id,favorite_id),FOREIGN KEY(collection_id) REFERENCES favorite_collections(id) ON DELETE CASCADE,FOREIGN KEY(favorite_id) REFERENCES favorites(id) ON DELETE CASCADE);
CREATE INDEX IF NOT EXISTS idx_favorite_collection_reverse ON favorite_collection_items(favorite_id,collection_id);
CREATE TABLE IF NOT EXISTS favorite_seasons(favorite_id INTEGER NOT NULL,season INTEGER NOT NULL CHECK(season BETWEEN 0 AND 999),title TEXT NOT NULL DEFAULT '',episodes INTEGER NOT NULL CHECK(episodes BETWEEN 1 AND 1000),PRIMARY KEY(favorite_id,season),FOREIGN KEY(favorite_id) REFERENCES favorites(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS favorite_episodes(favorite_id INTEGER NOT NULL,season INTEGER NOT NULL,episode INTEGER NOT NULL CHECK(episode BETWEEN 1 AND 1000),watched_at TEXT NOT NULL,PRIMARY KEY(favorite_id,season,episode),FOREIGN KEY(favorite_id,season) REFERENCES favorite_seasons(favorite_id,season) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS workspace_requests(user_id INTEGER NOT NULL,request_key TEXT NOT NULL,payload_hash TEXT NOT NULL,response_json TEXT NOT NULL,created_at TEXT NOT NULL,PRIMARY KEY(user_id,request_key),FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS recent_entities(user_id INTEGER NOT NULL,kind TEXT NOT NULL,entity_id INTEGER NOT NULL,opened_at TEXT NOT NULL,PRIMARY KEY(user_id,kind,entity_id),FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE);
SQL);
}
function favorite_row(PDO $db,int $uid,int $id,bool $deleted=false): ?array {
    $q=$db->prepare('SELECT * FROM favorites WHERE id=? AND user_id=?'.($deleted?'':' AND deleted_at IS NULL'));$q->execute([$id,$uid]);return $q->fetch()?:null;
}
function favorite_collection_names(PDO $db,int $uid,int $id): array {
    $q=$db->prepare('SELECT c.name FROM favorite_collections c JOIN favorite_collection_items m ON m.collection_id=c.id JOIN favorites f ON f.id=m.favorite_id WHERE m.favorite_id=? AND c.user_id=? AND f.user_id=c.user_id ORDER BY c.name');$q->execute([$id,$uid]);return $q->fetchAll(PDO::FETCH_COLUMN);
}
function favorite_names(string $raw,int $limit=50): array {
    $out=[];foreach(preg_split('/[\r\n,،]+/u',$raw) as $name){$name=trim($name);if($name==='')continue;if(text_len($name)>100)throw new InvalidArgumentException('نام مجموعه یا برچسب حداکثر صد نویسه باشد.');$out[$name]=true;}if(count($out)>$limit)throw new InvalidArgumentException('تعداد مجموعه‌ها یا برچسب‌ها زیاد است.');return array_keys($out);
}
function favorite_set_collections(PDO $db,int $uid,int $id,array $names): void {
    foreach($names as $name){$db->prepare('INSERT OR IGNORE INTO favorite_collections(user_id,name,created_at) VALUES(?,?,?)')->execute([$uid,$name,now()]);}
    $db->prepare('DELETE FROM favorite_collection_items WHERE favorite_id=?')->execute([$id]);
    foreach($names as $name)$db->prepare('INSERT INTO favorite_collection_items(collection_id,favorite_id) SELECT id,? FROM favorite_collections WHERE user_id=? AND name=?')->execute([$id,$uid,$name]);
}
function favorite_state(PDO $db,array $row): array {
    $id=(int)$row['id'];$uid=(int)$row['user_id'];$q=$db->prepare('SELECT season,title,episodes FROM favorite_seasons WHERE favorite_id=? ORDER BY season');$q->execute([$id]);$seasons=$q->fetchAll();$q=$db->prepare('SELECT season,episode,watched_at FROM favorite_episodes WHERE favorite_id=? ORDER BY season,episode');$q->execute([$id]);
    return ['item'=>$row,'collections'=>favorite_collection_names($db,$uid,$id),'seasons'=>$seasons,'episodes'=>$q->fetchAll()];
}
function favorite_snapshot(PDO $db,int $uid,int $id,string $reason): void {
    $row=favorite_row($db,$uid,$id,true);if(!$row)return;$json=json_encode(favorite_state($db,$row),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $db->prepare('INSERT INTO favorite_history(favorite_id,user_id,reason,snapshot_json,created_at) VALUES(?,?,?,?,?)')->execute([$id,$uid,$reason,$json,now()]);
    $db->prepare('DELETE FROM favorite_history WHERE favorite_id=? AND id NOT IN (SELECT id FROM favorite_history WHERE favorite_id=? ORDER BY id DESC LIMIT 50)')->execute([$id,$id]);
}
function favorite_assert_revision(array $row,array $input): void {
    if((int)($input['revision']??0)!==(int)$row['revision'])throw new RuntimeException('این مورد تغییر کرده؛ پیش‌نویس را حفظ کن و صفحه را تازه کن.',409);
}
function favorite_duplicate(PDO $db,int $uid,array $input,int $except=0): ?array {
    $kind=(string)($input['kind']??'');$details=isset($input['details_json'])?(json_decode($input['details_json'],true)?:[]):$input;
    $keys=[];if(in_array($kind,['movie','tv'],true)){
        if(preg_match('/^tt\d{5,12}$/D',(string)($details['imdb_id']??'')))$keys['imdb_id']=(string)$details['imdb_id'];
        if(preg_match('/^[1-9]\d*$/D',(string)($details['tmdb_id']??'')))$keys['tmdb_id']=(string)$details['tmdb_id'];
    }elseif($kind==='book'){$isbn=strtoupper(preg_replace('/[^0-9Xx]/','',(string)($details['isbn']??'')));if(in_array(strlen($isbn),[10,13],true))$keys['isbn']=$isbn;}
    if(!$keys)return null;$q=$db->prepare('SELECT id,title,details_json FROM favorites WHERE user_id=? AND kind=? AND deleted_at IS NULL AND id<>?');$q->execute([$uid,$kind,$except]);
    foreach($q as $row){$d=json_decode($row['details_json'],true)?:[];foreach($keys as $key=>$value){$other=(string)($d[$key]??'');if($key==='isbn')$other=strtoupper(preg_replace('/[^0-9Xx]/','',$other));if($other===$value)return $row;}}return null;
}
function favorite_mutate(PDO $db,int $uid,array $input,string $operation): int {
    db_begin_write_transaction($db);try{
        $id=(int)($input['id']??0);$row=favorite_row($db,$uid,$id,$operation==='restore');if(!$row)throw new InvalidArgumentException('مورد در دسترس نیست.');favorite_assert_revision($row,$input);if($operation!=='history')favorite_snapshot($db,$uid,$id,$operation);
        if($operation==='trash')$db->prepare('UPDATE favorites SET deleted_at=?,updated_at=?,revision=revision+1 WHERE id=?')->execute([now(),now(),$id]);
        elseif($operation==='restore'){
            if(favorite_duplicate($db,$uid,$row,$id))throw new InvalidArgumentException('یک عنوان با همین شناسه موجود است؛ ابتدا مورد موجود را بررسی کن.');
            $db->prepare('UPDATE favorites SET deleted_at=NULL,updated_at=?,revision=revision+1 WHERE id=?')->execute([now(),$id]);
        }elseif($operation==='history'){
            $q=$db->prepare('SELECT snapshot_json FROM favorite_history WHERE id=? AND favorite_id=? AND user_id=?');$q->execute([(int)($input['history_id']??0),$id,$uid]);$state=json_decode((string)$q->fetchColumn(),true);if(!is_array($state)||!isset($state['item']))throw new InvalidArgumentException('نسخهٔ انتخابی معتبر نیست.');$saved=$state['item'];favorite_snapshot($db,$uid,$id,$operation);
            if(favorite_duplicate($db,$uid,$saved,$id))throw new InvalidArgumentException('بازگردانی شناسهٔ تکراری ایجاد می‌کند.');
            $columns=['kind','title','original_title','status','year','genres','tags','poster_url','summary','notes','rating','links_json','details_json'];$values=[];foreach($columns as $col)$values[]=$saved[$col]??$row[$col];$db->prepare('UPDATE favorites SET '.implode(',',array_map(fn($c)=>$c.'=?',$columns)).',revision=revision+1,updated_at=? WHERE id=?')->execute([...$values,now(),$id]);
            favorite_set_collections($db,$uid,$id,$state['collections']??[]);favorite_replace_seasons($db,$id,$state['seasons']??[],$state['episodes']??[]);
        }elseif($operation==='progress'){
            $d=json_decode($row['details_json'],true)?:[];
            if($row['kind']==='book'){$page=filter_var($input['page']??null,FILTER_VALIDATE_INT);$pages=(int)($d['pages']??0);if($page===false||$page<0||($pages>0&&$page>$pages))throw new InvalidArgumentException('شمارهٔ صفحه معتبر نیست.');$d['page']=(string)$page;if($page>0&&empty($d['started_on']))$d['started_on']=date('Y-m-d');if($pages>0&&$page===$pages)$d['finished_on']=date('Y-m-d');}
            elseif($row['kind']==='tv'){
                $q=$db->prepare('SELECT season,episodes FROM favorite_seasons WHERE favorite_id=? ORDER BY season');$q->execute([$id]);$seasons=$q->fetchAll();$q=$db->prepare('SELECT season,episode FROM favorite_episodes WHERE favorite_id=?');$q->execute([$id]);$watched=[];foreach($q as $ep)$watched[$ep['season'].':'.$ep['episode']]=true;$found=false;
                foreach($seasons as $season){for($ep=1;$ep<=(int)$season['episodes'];$ep++){if(!isset($watched[$season['season'].':'.$ep])){$db->prepare('INSERT INTO favorite_episodes VALUES(?,?,?,?)')->execute([$id,$season['season'],$ep,now()]);$d['season']=(string)$season['season'];$d['episode']=(string)$ep;$found=true;break 2;}}}
                if(!$found)throw new InvalidArgumentException('قسمت ناتمامی وجود ندارد؛ فصل جدید را اضافه کن.');
            }else throw new InvalidArgumentException('ثبت پیشرفت فقط برای کتاب و سریال است.');
            $db->prepare('UPDATE favorites SET details_json=?,revision=revision+1,updated_at=? WHERE id=?')->execute([json_encode($d,JSON_UNESCAPED_UNICODE),now(),$id]);
        }else throw new InvalidArgumentException('عملیات معتبر نیست.');
        $db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function favorite_replace_seasons(PDO $db,int $id,array $seasons,array $episodes): void {
    $db->prepare('DELETE FROM favorite_seasons WHERE favorite_id=?')->execute([$id]);
    foreach($seasons as $s)$db->prepare('INSERT INTO favorite_seasons VALUES(?,?,?,?)')->execute([$id,(int)$s['season'],(string)$s['title'],(int)$s['episodes']]);
    foreach($episodes as $e)$db->prepare('INSERT INTO favorite_episodes VALUES(?,?,?,?)')->execute([$id,(int)$e['season'],(int)$e['episode'],(string)$e['watched_at']]);
}
function favorite_season_save(PDO $db,int $uid,array $input): int {
    db_begin_write_transaction($db);try{
        $id=(int)($input['id']??0);$row=favorite_get($db,$uid,$id);if(!$row||$row['kind']!=='tv')throw new InvalidArgumentException('سریال در دسترس نیست.');favorite_assert_revision($row,$input);
        $season=filter_var($input['season_number']??null,FILTER_VALIDATE_INT);$count=filter_var($input['episodes_count']??null,FILTER_VALIDATE_INT);if($season===false||$season<0||$season>999||$count===false||$count<1||$count>1000)throw new InvalidArgumentException('فصل و تعداد قسمت معتبر وارد کن.');
        $q=$db->prepare('SELECT MAX(episode) FROM favorite_episodes WHERE favorite_id=? AND season=?');$q->execute([$id,$season]);if((int)$q->fetchColumn()>$count)throw new InvalidArgumentException('قسمت ثبت‌شده‌ای بیرون از تعداد جدید است؛ ابتدا وضعیت آن را اصلاح کن.');
        $q=$db->prepare('SELECT COALESCE(SUM(episodes),0) FROM favorite_seasons WHERE favorite_id=? AND season<>?');$q->execute([$id,$season]);if((int)$q->fetchColumn()+$count>20000)throw new InvalidArgumentException('حداکثر بیست هزار قسمت برای یک سریال مجاز است.');
        favorite_snapshot($db,$uid,$id,'season');$db->prepare('INSERT INTO favorite_seasons VALUES(?,?,?,?) ON CONFLICT(favorite_id,season) DO UPDATE SET title=excluded.title,episodes=excluded.episodes')->execute([$id,$season,favorite_text($input,'season_title',200),$count]);
        $db->prepare('UPDATE favorites SET revision=revision+1,updated_at=? WHERE id=?')->execute([now(),$id]);$db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function favorite_episode_toggle(PDO $db,int $uid,array $input): int {
    db_begin_write_transaction($db);try{
        $id=(int)($input['id']??0);$row=favorite_get($db,$uid,$id);if(!$row||$row['kind']!=='tv')throw new InvalidArgumentException('سریال در دسترس نیست.');favorite_assert_revision($row,$input);$s=(int)($input['season']??-1);$ep=(int)($input['episode']??0);
        $q=$db->prepare('SELECT episodes FROM favorite_seasons WHERE favorite_id=? AND season=?');$q->execute([$id,$s]);$max=(int)$q->fetchColumn();if($ep<1||$ep>$max)throw new InvalidArgumentException('قسمت معتبر نیست.');
        favorite_snapshot($db,$uid,$id,'episode');$q=$db->prepare('DELETE FROM favorite_episodes WHERE favorite_id=? AND season=? AND episode=?');$q->execute([$id,$s,$ep]);if(!$q->rowCount())$db->prepare('INSERT INTO favorite_episodes VALUES(?,?,?,?)')->execute([$id,$s,$ep,now()]);
        $q=$db->prepare('SELECT season,episode FROM favorite_episodes WHERE favorite_id=? ORDER BY watched_at DESC,rowid DESC LIMIT 1');$q->execute([$id]);$last=$q->fetch();$details=json_decode($row['details_json'],true)?:[];$details['season']=$last?(string)$last['season']:'';$details['episode']=$last?(string)$last['episode']:'';
        $db->prepare('UPDATE favorites SET details_json=?,revision=revision+1,updated_at=? WHERE id=?')->execute([json_encode($details,JSON_UNESCAPED_UNICODE),now(),$id]);$db->commit();return $id;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function favorite_bulk(PDO $db,int $uid,array $input): int {
    $ids=$input['ids']??[];if(!is_array($ids)||!$ids||count($ids)>100)throw new InvalidArgumentException('یک تا صد مورد انتخاب کن.');$revisions=$input['revisions']??[];if(!is_array($revisions))throw new InvalidArgumentException('نسخه‌ها معتبر نیستند.');$ids=array_unique(array_map('intval',$ids));$operation=favorite_text($input,'operation',30);$input['value']=$input['bulk_'.$operation]??$input['value']??'';
    db_begin_write_transaction($db);try{
        foreach($ids as $id){$row=favorite_get($db,$uid,$id);if(!$row)throw new InvalidArgumentException('یکی از موارد در دسترس نیست.');favorite_assert_revision($row,['revision'=>$revisions[$id]??0]);favorite_snapshot($db,$uid,$id,'bulk_'.$operation);
            if($operation==='status'){$value=favorite_text($input,'value',30);if(!isset(favorite_statuses($row['kind'])[$value]))throw new InvalidArgumentException('وضعیت معتبر نیست.');$db->prepare('UPDATE favorites SET status=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$value,now(),$id]);}
            elseif($operation==='rating'){$value=filter_var($input['value']??null,FILTER_VALIDATE_INT);if($value===false||$value<0||$value>10)throw new InvalidArgumentException('امتیاز معتبر نیست.');$db->prepare('UPDATE favorites SET rating=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$value,now(),$id]);}
            elseif($operation==='tags'){$names=favorite_names($row['tags'].'،'.favorite_text($input,'value',2000));$db->prepare('UPDATE favorites SET tags=?,revision=revision+1,updated_at=? WHERE id=?')->execute([implode('، ',$names),now(),$id]);}
            elseif($operation==='collection'){$names=array_unique(array_merge(favorite_collection_names($db,$uid,$id),favorite_names(favorite_text($input,'value',2000))));favorite_set_collections($db,$uid,$id,$names);$db->prepare('UPDATE favorites SET revision=revision+1,updated_at=? WHERE id=?')->execute([now(),$id]);}
            else throw new InvalidArgumentException('عملیات گروهی معتبر نیست.');
        }$db->commit();return count($ids);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

<?php
/** Lossless private library exchange. Local IDs and ownership are never imported. */
function library_key(string $key): string {if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new InvalidArgumentException('شناسهٔ فایل معتبر نیست.');return $key;}
function library_item_input(array $row): array {
    $details=json_decode((string)($row['details_json']??'{}'),true,32,JSON_THROW_ON_ERROR);$links=json_decode((string)($row['links_json']??'[]'),true,32,JSON_THROW_ON_ERROR);
    if(!is_array($details)||!is_array($links)||count($links)>30)throw new InvalidArgumentException('جزئیات فایل معتبر نیست.');
    foreach($links as $url)if(!is_string($url)||normalize_http_url($url)==='')throw new InvalidArgumentException('پیوند ورودی معتبر نیست.');
    $fields=['kind','title','original_title','status','year','genres','tags','poster_url','summary','notes','rating'];$out=[];foreach($fields as $key){$v=$row[$key]??($key==='rating'?0:'');if(!is_scalar($v)||text_len((string)$v)>30000)throw new InvalidArgumentException('فیلد ورودی معتبر نیست.');$out[$key]=$v;}
    foreach(['director','cast','author','translator','publisher','isbn','season','episode','page','pages','quotes','tmdb_id','tmdb_rating','imdb_id','started_on','finished_on'] as $key){$v=$details[$key]??'';if(!is_scalar($v)||text_len((string)$v)>15000)throw new InvalidArgumentException('مشخصات ورودی معتبر نیست.');$out[$key]=(string)$v;}
    $out['links']=implode("\n",$links);return $out;
}
function library_validate_state(array $state): void {
    if(!isset($state['item'])||!is_array($state['item']))throw new InvalidArgumentException('رکورد ورودی معتبر نیست.');$input=library_item_input($state['item']);
    if(!isset(favorite_kinds()[(string)$input['kind']])||!isset(favorite_statuses((string)$input['kind'])[(string)$input['status']])||trim((string)$input['title'])==='')throw new InvalidArgumentException('نوع یا وضعیت ورودی معتبر نیست.');
    if(!is_numeric($input['rating'])||(int)$input['rating']<0||(int)$input['rating']>10)throw new InvalidArgumentException('امتیاز ورودی معتبر نیست.');
    if($input['poster_url']!==''&&normalize_http_url((string)$input['poster_url'])==='')throw new InvalidArgumentException('پوستر ورودی معتبر نیست.');
    foreach(['kind'=>20,'title'=>300,'original_title'=>300,'status'=>20,'year'=>20,'genres'=>500,'tags'=>500,'poster_url'=>2000,'summary'=>15000,'notes'=>30000] as $field=>$limit)favorite_text($input,$field,$limit);
    foreach(['director','cast','author','translator','publisher','isbn','season','episode','page','pages','quotes','tmdb_id','tmdb_rating','imdb_id','started_on','finished_on'] as $field)favorite_text($input,$field,$field==='quotes'?15000:2000);
    foreach(['season','episode','page','pages'] as $field)if($input[$field]!==''&&!preg_match('/^\d{1,7}$/D',$input[$field]))throw new InvalidArgumentException('پیشرفت ورودی معتبر نیست.');
    foreach(['started_on','finished_on'] as $field)if($input[$field]!==''&&normalize_jalali_or_gregorian_date($input[$field])==='')throw new InvalidArgumentException('تاریخ ورودی معتبر نیست.');
    $names=$state['collections']??[];if(!is_array($names)||count($names)>50)throw new InvalidArgumentException('مجموعه‌های ورودی معتبر نیستند.');foreach($names as $name){if(!is_string($name)||trim($name)===''||text_len($name)>100||preg_match('/[\r\n,،]/u',$name))throw new InvalidArgumentException('نام مجموعه معتبر نیست.');}
    $seasons=$state['seasons']??[];$episodes=$state['episodes']??[];if(!is_array($seasons)||!is_array($episodes)||count($seasons)>1000||count($episodes)>20000)throw new InvalidArgumentException('فصل‌ها یا قسمت‌ها بیش از حد هستند.');$limits=[];$seen=[];
    foreach($seasons as $s){if(!is_array($s)||!is_int($s['season']??null)||!is_int($s['episodes']??null)||$s['season']<0||$s['season']>999||$s['episodes']<1||$s['episodes']>1000||!is_string($s['title']??null)||text_len($s['title'])>200||isset($limits[$s['season']]))throw new InvalidArgumentException('فصل ورودی معتبر نیست.');$limits[$s['season']]=$s['episodes'];}if(array_sum($limits)>20000)throw new InvalidArgumentException('تعداد قسمت‌ها بیش از حد مجاز است.');
    foreach($episodes as $e){if(!is_array($e)||!is_int($e['season']??null)||!is_int($e['episode']??null)||$e['episode']<1||$e['episode']>($limits[$e['season']]??0)||!is_string($e['watched_at']??null)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$e['watched_at'])||isset($seen[$e['season'].':'.$e['episode']]))throw new InvalidArgumentException('قسمت ورودی معتبر نیست.');$seen[$e['season'].':'.$e['episode']]=true;}
}
function library_export_core(PDO $db,int $uid): array {
    if(!module_user_can($db,$uid,'favorites','view'))throw new InvalidArgumentException('دسترسی مجاز نیست.');
    $q=$db->prepare('SELECT * FROM favorites WHERE user_id=? ORDER BY id');$q->execute([$uid]);$items=[];
    foreach($q->fetchAll() as $row){$state=favorite_state($db,$row);unset($state['item']['id'],$state['item']['user_id']);$history=$db->prepare('SELECT reason,snapshot_json,created_at FROM favorite_history WHERE favorite_id=? AND user_id=? ORDER BY id');$history->execute([$row['id'],$uid]);$state['history']=[];
        foreach($history as $h){$past=json_decode($h['snapshot_json'],true,64,JSON_THROW_ON_ERROR);unset($past['item']['id'],$past['item']['user_id']);$state['history'][]=['reason'=>$h['reason'],'created_at'=>$h['created_at'],'state'=>$past];}$state['connections']=[];
        $state['connections']=library_connections($db,$uid,'favorite_id',(int)$row['id']);$items[]=$state;
    }
    $bookmarks=[];if(module_user_can($db,$uid,'links','view')){$q=$db->prepare('SELECT * FROM links WHERE user_id=? ORDER BY id');$q->execute([$uid]);foreach($q->fetchAll() as $row){$entry=['item'=>$row,'tags'=>get_link_tags($db,(int)$row['id']),'connections'=>library_connections($db,$uid,'link_id',(int)$row['id'])];unset($entry['item']['id'],$entry['item']['user_id']);$bookmarks[]=$entry;}}
    return ['format'=>'MiniNote-library','format_version'=>1,'app_version'=>advanced_current_version(),'exported_at'=>date(DATE_ATOM),'items'=>$items,'bookmarks'=>$bookmarks];
}
function library_decode(string $json): array {
    if(strlen($json)>16777216)throw new InvalidArgumentException('فایل JSON حداکثر شانزده مگابایت باشد.');
    try{$data=json_decode($json,true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new InvalidArgumentException('ساختار JSON معتبر نیست.');}
    if(!is_array($data)||($data['format']??'')!=='MiniNote-library'||($data['format_version']??0)!==1||!is_array($data['items']??null)||count($data['items'])>2000)throw new InvalidArgumentException('فرمت یا تعداد رکوردها پشتیبانی نمی‌شود.');$seen=[];
    foreach($data['items'] as $state){if(!is_array($state))throw new InvalidArgumentException('رکورد معتبر نیست.');library_validate_state($state);$key=library_key((string)($state['item']['library_key']??''));if(isset($seen[$key]))throw new InvalidArgumentException('شناسهٔ تکراری در فایل.');$seen[$key]=true;
        if(!is_array($state['history']??[])||count($state['history']??[])>50)throw new InvalidArgumentException('تاریخچه بیش از حد است.');foreach($state['history']??[] as $h){if(!is_array($h)||!is_string($h['reason']??null)||strlen($h['reason'])>100||!is_string($h['created_at']??null)||strlen($h['created_at'])>32)throw new InvalidArgumentException('تاریخچه معتبر نیست.');library_validate_state($h['state']??[]);}
        if(!is_array($state['connections']??[])||count($state['connections']??[])>1000)throw new InvalidArgumentException('اتصال‌ها بیش از حد هستند.');
        foreach($state['connections']??[] as $c){if(!is_array($c)||!in_array($c['kind']??'',['checklist','project'],true)||!is_array($c['container']??null)||!is_array($c['nodes']??null)||!count($c['nodes'])||count($c['nodes'])>21)throw new InvalidArgumentException('اتصال ورودی معتبر نیست.');library_key((string)($c['container']['key']??''));foreach(['title','description'] as $field)if(!is_string($c['container'][$field]??null)||text_len($c['container'][$field])>10000)throw new InvalidArgumentException('مقصد ورودی معتبر نیست.');
            $nodes=[];foreach($c['nodes'] as $node){if(!is_array($node))throw new InvalidArgumentException('کار ورودی معتبر نیست.');$key=library_key((string)($node['key']??''));if(isset($nodes[$key]))throw new InvalidArgumentException('چرخه در کار ورودی.');$nodes[$key]=true;
                foreach(['title','description','link_url'] as $f)if(!is_string($node[$f]??null)||text_len($node[$f])>10000)throw new InvalidArgumentException('فیلد کار معتبر نیست.');if($node['title']===''||($node['link_url']!==''&&normalize_http_url($node['link_url'])===''))throw new InvalidArgumentException('عنوان یا پیوند کار معتبر نیست.');
                foreach(['completed_at','reminder_at'] as $f)if(($node[$f]??null)!==null&&(!is_string($node[$f])||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$node[$f])))throw new InvalidArgumentException('تاریخ کار معتبر نیست.');
                if(!in_array($node['is_done']??null,[0,1],true)||!is_numeric($node['weight']??null)||$node['weight']<.1||$node['weight']>100||!is_int($node['position']??null)||abs($node['position'])>1000000)throw new InvalidArgumentException('ترتیب یا وزن کار معتبر نیست.');
            }
        }
    }
    $bookmarks=$data['bookmarks']??[];if(!is_array($bookmarks)||count($bookmarks)>2000)throw new InvalidArgumentException('تعداد پیوندهای ورودی معتبر نیست.');$seen=[];
    foreach($bookmarks as $entry){$row=$entry['item']??null;if(!is_array($row))throw new InvalidArgumentException('پیوند ورودی معتبر نیست.');$key=library_key((string)($row['library_key']??''));if(isset($seen[$key]))throw new InvalidArgumentException('شناسه پیوند تکراری است.');$seen[$key]=true;
        foreach(['title'=>300,'description'=>30000,'folder'=>1000,'link_type'=>100] as $field=>$limit)favorite_text($row,$field,$limit);
        foreach(['url','favicon_url','final_url'] as $field){$url=favorite_text($row,$field,4000);if(($field==='url'||$url!=='')&&normalize_http_url($url)==='')throw new InvalidArgumentException('نشانی پیوند معتبر نیست.');}
        if(!is_array($entry['tags']??[])||count($entry['tags']??[])>100)throw new InvalidArgumentException('برچسب‌های پیوند معتبر نیستند.');foreach($entry['tags']??[] as $tag)if(!is_string($tag)||text_len($tag)>100)throw new InvalidArgumentException('برچسب پیوند معتبر نیست.');
        $dummy=['item'=>['library_key'=>$key,'kind'=>'other','title'=>'Link validation','status'=>'unseen','links_json'=>'[]','details_json'=>'{}'],'connections'=>$entry['connections']??[]];library_decode(json_encode(['format'=>'MiniNote-library','format_version'=>1,'items'=>[$dummy]],JSON_THROW_ON_ERROR));
    }return $data;
}
function library_preview(PDO $db,int $uid,array $data): array {
    $counts=['new'=>0,'existing'=>0,'duplicates'=>0,'connections'=>0];foreach($data['items'] as $state){$q=$db->prepare('SELECT id FROM favorites WHERE user_id=? AND library_key=?');$q->execute([$uid,$state['item']['library_key']]);if($q->fetchColumn())$counts['existing']++;elseif(favorite_duplicate($db,$uid,$state['item']))$counts['duplicates']++;else $counts['new']++;$counts['connections']+=count($state['connections']??[]);}foreach($data['bookmarks']??[] as $entry){$q=$db->prepare('SELECT id FROM links WHERE user_id=? AND (library_key=? OR normalized_url=?)');$q->execute([$uid,$entry['item']['library_key'],normalized_link_url($entry['item']['url'])]);if($q->fetchColumn())$counts['existing']++;else $counts['new']++;$counts['connections']+=count($entry['connections']??[]);}return $counts;
}
function library_import(PDO $db,int $uid,array $data): array {
    if(!module_user_can($db,$uid,'favorites','create'))throw new InvalidArgumentException('اجازهٔ ورود علاقه‌مندی را نداری.');$data=library_decode(json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));$counts=['new'=>0,'skipped'=>0];db_begin_write_transaction($db);$GLOBALS['mininote_library_importing']=true;try{
        foreach($data['items'] as $state){$row=$state['item'];$q=$db->prepare('SELECT id FROM favorites WHERE user_id=? AND library_key=?');$q->execute([$uid,$row['library_key']]);$id=(int)$q->fetchColumn();if($id||(empty($row['deleted_at'])&&favorite_duplicate($db,$uid,$row))){$counts['skipped']++;continue;}
            $input=library_item_input($row);$input['collections']=implode('، ',$state['collections']??[]);$GLOBALS['mininote_library_importing_deleted']=!empty($row['deleted_at']);$id=favorite_save($db,$uid,$input);$GLOBALS['mininote_library_importing_deleted']=false;$db->prepare('UPDATE favorites SET library_key=?,deleted_at=?,created_at=? WHERE id=?')->execute([$row['library_key'],empty($row['deleted_at'])?null:library_timestamp($row['deleted_at']),library_timestamp($row['created_at']??null),$id]);favorite_replace_seasons($db,$id,$state['seasons']??[],$state['episodes']??[]);
            foreach($state['history']??[] as $h){$past=$h['state'];$past['item']['id']=$id;$past['item']['user_id']=$uid;$db->prepare('INSERT INTO favorite_history(favorite_id,user_id,reason,snapshot_json,created_at) VALUES(?,?,?,?,?)')->execute([$id,$uid,$h['reason'],json_encode($past,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),library_timestamp($h['created_at'])]);}
            library_import_connections($db,$uid,$id,'favorite_id',$state['connections']??[]);$counts['new']++;
        }
        foreach($data['bookmarks']??[] as $entry){if(!module_user_can($db,$uid,'links','create'))throw new InvalidArgumentException('اجازه ورود پیوندها را نداری.');$row=$entry['item'];$normalized=normalized_link_url($row['url']);$q=$db->prepare('SELECT id FROM links WHERE user_id=? AND (library_key=? OR normalized_url=?)');$q->execute([$uid,$row['library_key'],$normalized]);if($q->fetchColumn()){$counts['skipped']++;continue;}
            $fields=['title','url','link_type','folder','description','favicon_url','is_favorite','click_count','last_opened_at','source','source_folder','source_guid','source_added_at','source_modified_at','imported_at','health_status','http_status','final_url','last_checked_at','failure_count','last_error','created_at','updated_at','library_key'];$values=[];
            foreach($fields as $field){$value=$row[$field]??'';if(in_array($field,['is_favorite','click_count','http_status','failure_count'],true))$value=max(0,(int)$value);elseif(str_ends_with($field,'_at'))$value=$value===''||$value===null?null:library_timestamp($value);else $value=favorite_text($row,$field,30000);if(in_array($field,['created_at','updated_at'],true)&&!$value)$value=now();$values[]=$value;}
            $db->prepare('INSERT INTO links(user_id,normalized_url,'.implode(',',$fields).') VALUES('.implode(',',array_fill(0,count($fields)+2,'?')).')')->execute([$uid,$normalized,...$values]);$id=(int)$db->lastInsertId();save_link_tags($db,$uid,$id,$entry['tags']??[]);if($row['folder']!=='')ensure_link_folder($db,$uid,$row['folder']);library_import_connections($db,$uid,$id,'link_id',$entry['connections']??[]);$counts['new']++;
        }$db->commit();return $counts;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{$GLOBALS['mininote_library_importing']=false;$GLOBALS['mininote_library_importing_deleted']=false;}
}
function library_timestamp($value): string {return is_string($value)&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value)?$value:now();}
function favorite_import_post(PDO $db,int $uid,array $config): void {
    $file=$_FILES['library_json']??null;if(!is_array($file)||(int)($file['error']??1)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name'])||(int)$file['size']>16777216)throw new InvalidArgumentException('فایل JSON حداکثر شانزده مگابایت انتخاب کن.');
    $data=library_decode((string)file_get_contents($file['tmp_name']));if(empty($_POST['confirm_import'])){$counts=library_preview($db,$uid,$data);flash('پیش‌نمایش: '.fa_digits($counts['new']).' جدید، '.fa_digits($counts['existing']).' موجود، '.fa_digits($counts['duplicates']).' شناسهٔ تکراری. برای ورود، فایل را دوباره انتخاب و گزینهٔ تأیید را روشن کن.');redirect(url('favorites'));}
    $result=library_import($db,$uid,$data);flash('واردشده: '.fa_digits($result['new']).'؛ موجود و حفظ‌شده: '.fa_digits($result['skipped']));redirect(url('favorites'));
}

function library_connections(PDO $db,int $uid,string $sourceColumn,int $sourceId): array {
    $connections=[];
        $links=$db->prepare("SELECT * FROM favorite_tasks WHERE $sourceColumn=?");$links->execute([$sourceId]);
        foreach($links as $link){$kind=$link['checklist_item_id']?'checklist':'project';$module=$kind==='checklist'?'checklists':'projects';if(!module_user_can($db,$uid,$module,'view'))continue;$table=$kind==='checklist'?'checklist_items':'project_stages';$owner=$kind==='checklist'?'checklist_id':'project_id';$parent=$kind==='checklist'?'parent_item_id':'parent_stage_id';$id=(int)($link['checklist_item_id']?:$link['project_stage_id']);$nodes=[];$seen=[];$container=null;
            while($id){if(isset($seen[$id])||count($seen)>=21)throw new InvalidArgumentException('درخت کار برای خروجی بیش از حد عمیق است.');$seen[$id]=true;$n=$db->prepare("SELECT * FROM $table WHERE id=?");$n->execute([$id]);$node=$n->fetch();if(!$node)throw new RuntimeException('Task graph missing');$container=owned_row($db,$module,(int)$node[$owner],$uid);if(!$container)throw new InvalidArgumentException('کار مرتبط در دسترس نیست.');
                $nodes[]=['key'=>$node['library_key'],'title'=>$node[$kind==='checklist'?'content':'title'],'description'=>$node['description'],'link_url'=>$node['link_url'],'position'=>(int)$node['position'],'is_done'=>(int)$node['is_done'],'completed_at'=>$node['completed_at'],'reminder_at'=>$node['reminder_at']??null,'weight'=>(float)($node['weight']??1)];$id=(int)($node[$parent]??0);
            }
            $connections[]=['kind'=>$kind,'container'=>['key'=>$container['library_key'],'title'=>$container['title'],'description'=>$container['description']],'nodes'=>array_reverse($nodes),'complete_status'=>(int)$link['complete_status'],'handled_at'=>$link['handled_at']];
        }
    return $connections;
}

function library_import_connections(PDO $db,int $uid,int $id,string $sourceColumn,array $connections): void {
            foreach($connections as $c){$kind=$c['kind'];$module=$kind==='checklist'?'checklists':'projects';$q=$db->prepare("SELECT id FROM $module WHERE user_id=? AND library_key=?");$q->execute([$uid,$c['container']['key']]);$owner=(int)$q->fetchColumn();if(!module_user_can($db,$uid,$module,$owner?'edit':'create'))throw new InvalidArgumentException('دسترسی مقصدهای فایل مجاز نیست؛ هیچ موردی وارد نشد.');
                if(!$owner){$db->prepare("INSERT INTO $module(user_id,title,description,library_key,created_at,updated_at) VALUES(?,?,?,?,?,?)")->execute([$uid,$c['container']['title'],$c['container']['description'],$c['container']['key'],now(),now()]);$owner=(int)$db->lastInsertId();}
                $table=$kind==='checklist'?'checklist_items':'project_stages';$ownerCol=$kind==='checklist'?'checklist_id':'project_id';$parentCol=$kind==='checklist'?'parent_item_id':'parent_stage_id';$titleCol=$kind==='checklist'?'content':'title';$parent=0;$task=0;
                foreach($c['nodes'] as $node){$q=$db->prepare("SELECT id,COALESCE($parentCol,0) parent FROM $table WHERE $ownerCol=? AND library_key=?");$q->execute([$owner,$node['key']]);$existing=$q->fetch();if($existing){if((int)$existing['parent']!==$parent)throw new InvalidArgumentException('ساختار مقصد موجود با فایل متفاوت است؛ ورود متوقف شد.');$task=(int)$existing['id'];}
                    else{$db->prepare("INSERT INTO $table($ownerCol,$parentCol,$titleCol,description,link_url,position,is_done,completed_at,reminder_at,library_key,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$owner,$parent?:null,$node['title'],$node['description'],$node['link_url'],$node['position'],$node['is_done'],$node['completed_at'],$node['reminder_at'],$node['key'],now(),now()]);$task=(int)$db->lastInsertId();if($kind==='project')$db->prepare('UPDATE project_stages SET weight=? WHERE id=?')->execute([$node['weight'],$task]);}$parent=$task;
                }
                $col=$kind==='checklist'?'checklist_item_id':'project_stage_id';$q=$db->prepare("SELECT $sourceColumn FROM favorite_tasks WHERE $col=?");$q->execute([$task]);$existing=$q->fetch();if($existing&&(int)$existing[$sourceColumn]!==$id)throw new InvalidArgumentException('کار مقصد به علاقه‌مندی دیگری متصل است.');
                if(!$existing)$db->prepare("INSERT INTO favorite_tasks($sourceColumn,$col,complete_status,handled_at,created_at) VALUES(?,?,?,?,?)")->execute([$id,$task,empty($c['complete_status'])?0:1,empty($c['handled_at'])?null:library_timestamp($c['handled_at']),now()]);
                if($kind==='checklist'){sync_checklist_completion($db,$owner);sync_checklist_applications($db,$owner);}else recalc_project_stage_completion($db,$task);
            }
}

function library_export(PDO $db,int $uid): array {
    $own=!$db->inTransaction();if($own)$db->beginTransaction();try{$out=library_export_core($db,$uid);if($own)$db->commit();return $out;}catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}

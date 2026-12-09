<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$root=dirname(__DIR__);
foreach(['db','functions','checklists','storage','auth','professional','modules','advanced','favorites','favorite_metadata','workspace'] as $file)require_once $root.'/app/'.$file.'.php';
$db=db(':memory:');initialize_schema($db);professional_initialize_schema($db);favorites_initialize_schema($db);modules_initialize_schema($db);
$ts=now();foreach([1,2] as $id)$db->prepare("INSERT INTO users(id,username,password_hash,display_name,role,created_at) VALUES(?,?,?,?,'admin',?)")->execute([$id,'fixture'.$id,'hash','Fixture',$ts]);advanced_initialize_schema($db);
$assert=static function($ok,$msg){if(!$ok)throw new RuntimeException($msg);};
$reject=static function(callable $fn,string $msg)use($assert){$failed=false;try{$fn();}catch(Throwable $e){$failed=true;}$assert($failed,$msg);};
$input=['kind'=>'movie','title'=>'فیلم 50%_off!','status'=>'planned','rating'=>8,'notes'=>'Private notes','links'=>"https://www.imdb.com/title/tt0133093/\nhttps://www.themoviedb.org/movie/603",'tmdb_id'=>'603','tmdb_rating'=>'8.2'];
$id=favorite_save($db,1,$input);$assert(favorite_get($db,2,$id)===null,'Cross user favorite visible');$reject(fn()=>favorite_save($db,2,$input+['id'=>$id,'revision'=>1]),'Cross user edit accepted');
$reject(fn()=>favorite_save($db,1,array_replace($input,['title'=>''])),'Empty title accepted');$reject(fn()=>favorite_save($db,1,array_replace($input,['links'=>'javascript:alert(1)'])),'Unsafe URL accepted');$reject(fn()=>favorite_save($db,1,array_replace($input,['rating'=>11])),'Invalid rating accepted');$reject(fn()=>favorite_save($db,1,array_replace($input,['title'=>['array']])),'Array title accepted');
$input['id']=$id;$input['revision']=1;$input['title']='New title';favorite_save($db,1,$input);$reject(fn()=>favorite_save($db,1,$input),'Stale revision overwrote edit');$assert(favorite_get($db,1,$id)['notes']==='Private notes','Notes lost');
$db->prepare('INSERT INTO checklists(user_id,title,created_at,updated_at) VALUES(1,?,?,?)')->execute(['List',$ts,$ts]);$list=(int)$db->lastInsertId();
$db->prepare('INSERT INTO projects(user_id,title,created_at,updated_at) VALUES(1,?,?,?)')->execute(['Project',$ts,$ts]);$project=(int)$db->lastInsertId();
$db->prepare('INSERT INTO project_stages(project_id,title,created_at,updated_at) VALUES(?,?,?,?)')->execute([$project,'Parent',$ts,$ts]);$parent=(int)$db->lastInsertId();
$connect=['ids'=>[$id],'target'=>'checklist','target_id'=>$list,'complete_status'=>1];favorite_connect($db,1,$connect);favorite_connect($db,1,$connect);$assert((int)$db->query('SELECT COUNT(*) FROM checklist_items')->fetchColumn()===1,'Duplicate task created');
$task=(int)$db->query('SELECT id FROM checklist_items')->fetchColumn();$db->prepare('UPDATE checklist_items SET is_done=1 WHERE id=?')->execute([$task]);sync_checklist_completion($db,$list);$assert(favorite_get($db,1,$id)['status']==='done','Opt in completion failed');
$db->prepare("UPDATE favorites SET status='active' WHERE id=?")->execute([$id]);$db->prepare('UPDATE checklist_items SET is_done=0 WHERE id=?')->execute([$task]);sync_checklist_completion($db,$list);$db->prepare('UPDATE checklist_items SET is_done=1 WHERE id=?')->execute([$task]);sync_checklist_completion($db,$list);$assert(favorite_get($db,1,$id)['status']==='active','Repeated task overwrote personal status');
$other=favorite_save($db,1,['kind'=>'book','title'=>'Book','status'=>'active','page'=>'12','pages'=>'200','notes'=>'Do not overwrite']);
$reject(fn()=>favorite_connect($db,1,['ids'=>[$other,999999],'target'=>'project','target_id'=>$project,'stage_id'=>$parent]),'Missing item accepted');$assert((int)$db->query('SELECT COUNT(*) FROM project_stages')->fetchColumn()===1,'Partial connection was committed');
favorite_connect($db,1,['ids'=>[$other],'target'=>'project','target_id'=>$project,'stage_id'=>$parent]);$child=(int)$db->query('SELECT MAX(id) FROM project_stages')->fetchColumn();
$db->prepare('UPDATE project_stages SET is_done=1 WHERE id=?')->execute([$child]);recalc_project_stage_completion($db,$child);$assert(favorite_get($db,1,$other)['status']==='active','Non opted-in completion changed status');
$assert(project_completion_metrics($db,$project)['percent']===100,'Parent progress inconsistent');
$edited=workspace_update_title($db,1,['kind'=>'project_stage','id'=>$child,'title'=>'Edited here','expected_title'=>'Book']);$assert($edited==='Edited here','Inline title failed');$reject(fn()=>workspace_update_title($db,1,['kind'=>'project_stage','id'=>$child,'title'=>'Lost update','expected_title'=>'Book']),'Stale title overwritten');
$reject(fn()=>workspace_update_title($db,2,['kind'=>'project_stage','id'=>$child,'title'=>'Other user','expected_title'=>'Edited here']),'Cross user task edit');
$assert(str_contains(favorite_task_badges($db,1,'project',$child),'favorite'),'Task backlink absent');
// Partial progress changes with each child even before its parent becomes complete.
favorite_connect($db,1,['ids'=>[$id],'target'=>'project','target_id'=>$project,'stage_id'=>$parent]);$assert(project_completion_metrics($db,$project)['percent']===50,'Partial nested progress not reflected');
$db->prepare('INSERT INTO links(user_id,title,url,created_at,updated_at) VALUES(1,?,?,?,?)')->execute(['Link','https://example.org',$ts,$ts]);$link=(int)$db->lastInsertId();favorite_connect($db,1,['link_ids'=>[$link],'target'=>'checklist','target_id'=>$list]);$assert((int)$db->query('SELECT COUNT(*) FROM favorite_tasks WHERE link_id IS NOT NULL')->fetchColumn()===1,'Existing link not connected');
$loc=favorite_tmdb_locator('https://www.imdb.com/title/tt0133093/?ref=test','movie');$assert($loc[1]==='/find/tt0133093'&&$loc[2]['external_source']==='imdb_id','IMDb resolution wrong');$assert(favorite_tmdb_locator('https://www.themoviedb.org/tv/1399-game-of-thrones','tv')[1]==='/tv/1399','TMDB URL wrong');
foreach(['https://imdb.com.attacker.test/title/tt0133093/','https://127.0.0.1/title/tt0133093/','https://www.themoviedb.org/movie/603'] as $url)$reject(fn()=>favorite_tmdb_locator($url,'tv'),'Unsafe/mismatched source accepted');
$reject(fn()=>favorite_tmdb_request(['tmdb_read_token'=>''],'/movie/603'),'Missing token not reported');
// Provider response contract, with a fixture transport; no live token is required.
$metadataSource=file_get_contents($root.'/app/favorite_metadata.php');
$from=strpos($metadataSource,'function favorite_tmdb_card');$to=strpos($metadataSource,'function favorite_metadata_action');
eval('namespace MetadataFixture; function favorite_tmdb_request($config,$path,$query=[]){return $GLOBALS["tmdb_fixture"];}'.substr($metadataSource,$from,$to-$from));
$GLOBALS['tmdb_fixture']=['id'=>603,'title'=>'The Matrix','original_title'=>'The Matrix','release_date'=>'1999-03-30','poster_path'=>'/poster.jpg','overview'=>'Summary','genres'=>[['name'=>'Science Fiction']],'credits'=>['crew'=>[['job'=>'Director','name'=>'Director Name']],'cast'=>[['name'=>'Actor Name']]],'imdb_id'=>'tt0133093','vote_average'=>8.2];
$meta=MetadataFixture\favorite_tmdb_detail([],603,'movie');
$assert($meta['director']==='Director Name'&&$meta['cast']==='Actor Name'&&$meta['tmdb_rating']==='8.2'&&$meta['year']==='1999'&&str_contains($meta['links'],'imdb.com/title/tt0133093'),'Metadata response mapping failed');
$GLOBALS['tmdb_fixture']=['movie_results'=>[$GLOBALS['tmdb_fixture']]];
$found=MetadataFixture\favorite_tmdb_search([],'tt0133093','movie');$assert($found[0]['id']===603,'IMDb find response mapping failed');
$assert($db->query('PRAGMA foreign_key_check')->fetch()===false,'Foreign keys invalid');
// Whole-list trash restore preserves the library connection as well as task rows.
$beforeConnections=(int)$db->query('SELECT COUNT(*) FROM favorite_tasks WHERE checklist_item_id IS NOT NULL')->fetchColumn();
$assert(professional_trash_entity($db,1,'checklist',$list),'List trash failed');
$trash=(int)$db->query('SELECT MAX(id) FROM trash_bin')->fetchColumn();[$restored,$message]=professional_restore_trash($db,1,$trash);$assert($restored,$message);
$assert((int)$db->query('SELECT COUNT(*) FROM favorite_tasks WHERE checklist_item_id IS NOT NULL')->fetchColumn()===$beforeConnections,'Trash restore dropped library connections');
// Removing the library item keeps task text, and removes only its connection.
$db->prepare('DELETE FROM favorites WHERE id=?')->execute([$other]);$assert((int)$db->query('SELECT COUNT(*) FROM project_stages WHERE id='.$child)->fetchColumn()===1,'Deleting favorite removed task');
echo "Favorites integration passed: ownership, validation, revisions, atomic bulk connections, opt-in status, partial progress, title conflicts, old links and metadata URL security\n";

<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/db.php';
require dirname(__DIR__).'/app/functions.php';
require dirname(__DIR__).'/app/professional.php';
require dirname(__DIR__).'/app/checklists.php';

$path=sys_get_temp_dir().'/mininote-workflow-'.bin2hex(random_bytes(6)).'.sqlite';
$assert=static function(bool $ok,string $message): void{if(!$ok)throw new RuntimeException($message);};
try{
    $db=db($path);initialize_schema($db);professional_initialize_schema($db);$ts=now();
    $insert=$db->prepare('INSERT INTO users(username,password_hash,display_name,created_at) VALUES(?,?,?,?)');
    $insert->execute(['fixture1','hash','Fixture 1',$ts]);$insert->execute(['fixture2','hash','Fixture 2',$ts]);
    $db->prepare('INSERT INTO checklists(user_id,title,created_at,updated_at) VALUES(1,?,?,?)')->execute(['Checklist',$ts,$ts]);$listId=(int)$db->lastInsertId();
    $root=checklist_add_item($db,1,$listId,0,['content'=>'Parent']);
    $child=checklist_add_item($db,1,$listId,$root,['content'=>'Child','description'=>'Keep this','link_url'=>'https://example.test']);
    $db->prepare('INSERT INTO projects(user_id,title,created_at,updated_at) VALUES(1,?,?,?)')->execute(['Project',$ts,$ts]);$projectId=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO project_stages(project_id,title,created_at,updated_at) VALUES(?,?,?,?)')->execute([$projectId,'Stage',$ts,$ts]);$stageId=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO project_stage_checklist_links(project_id,stage_id,checklist_id,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$projectId,$stageId,$listId,$ts,$ts]);
    sync_checklist_applications($db,$listId);
    $saved=checklist_update_item($db,1,$child,['content'=>'Edited','expected_revision'=>checklist_item_revision($db->query('SELECT * FROM checklist_items WHERE id='.$child)->fetch())]);
    $assert($saved['description']==='Keep this'&&$saved['link_url']==='https://example.test','Title-only edit lost details');
    $assert($db->query('SELECT title FROM project_stage_checklist_items WHERE checklist_item_id='.$child)->fetchColumn()==='Edited','Edit did not reach project mirror');
    foreach([
        [2,$child,['content'=>'Forbidden']],
        [1,$child,['content'=>'','expected_revision'=>checklist_item_revision($saved)]],
        [1,$child,['content'=>'Invalid link','link_url'=>'javascript:alert(1)']],
        [1,$child,['content'=>'Conflict','expected_revision'=>str_repeat('0',64)]],
    ] as [$uid,$id,$input]){
        $rejected=false;try{checklist_update_item($db,$uid,$id,$input);}catch(Throwable $e){$rejected=true;}
        $assert($rejected&&!$db->inTransaction(),'Invalid edit was accepted or left transaction open');
    }
    $db->exec("CREATE TRIGGER fail_mirror BEFORE UPDATE ON project_stage_checklist_items BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
    $failed=false;try{checklist_update_item($db,1,$child,['content'=>'Partial','expected_revision'=>checklist_item_revision($saved)]);}catch(Throwable $e){$failed=true;}
    $assert($failed&&$db->query('SELECT content FROM checklist_items WHERE id='.$child)->fetchColumn()==='Edited','Failed sync partially changed checklist');
    $db->exec('DROP TRIGGER fail_mirror');

    $other=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$other->exec('PRAGMA busy_timeout=1');
    db_begin_write_transaction($db);$locked=false;
    try{$other->exec("UPDATE users SET display_name='race' WHERE id=1");}catch(PDOException $e){$locked=true;}
    $assert($locked&&$db->inTransaction(),'Write transaction did not reserve a PDO-tracked writer lock');$db->rollBack();$other=null;

    $assert(professional_trash_entity($db,1,'checklist',$listId),'Trash transaction failed');
    $trashId=(int)$db->query('SELECT id FROM trash_bin')->fetchColumn();
    $db->prepare('INSERT INTO checklists(user_id,title,created_at,updated_at) VALUES(2,?,?,?)')->execute(['Other owner',$ts,$ts]);$otherList=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO checklist_items(id,checklist_id,content,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$root,$otherList,'Do not overwrite',$ts,$ts]);
    [$ok]=professional_restore_trash($db,1,$trashId);
    $assert(!$ok,'Restore silently overwrote an existing child ID');
    $assert($db->query('SELECT content FROM checklist_items WHERE id='.$root)->fetchColumn()==='Do not overwrite','Restore damaged other owner row');
    $assert(!owned_row($db,'checklists',$listId,1),'Failed restore left partial parent');
    $db->exec('DELETE FROM checklist_items WHERE id='.$root);
    [$ok,$message]=professional_restore_trash($db,1,$trashId);$assert($ok,$message);
    $assert((int)$db->query('SELECT COUNT(*) FROM checklist_items WHERE checklist_id='.$listId)->fetchColumn()===2,'Restore lost nested checklist');
    $assert((int)$db->query('SELECT COUNT(*) FROM project_stage_checklist_items WHERE stage_id='.$stageId)->fetchColumn()===2,'Restore lost project mirrors');
    $assert($db->query('PRAGMA foreign_key_check')->fetch()===false,'Foreign key integrity failed');
    echo "Workflow integration passed: write locking, ownership, edits, conflicts, atomic sync, trash and collision-safe restore\n";
}finally{
    $db=null;$other=null;foreach([$path,$path.'-wal',$path.'-shm'] as $file)if(is_file($file))unlink($file);
}

<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

require dirname(__DIR__).'/app/db.php';
require dirname(__DIR__).'/app/functions.php';
require dirname(__DIR__).'/app/professional.php';
require dirname(__DIR__).'/app/text_import.php';

$db = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
initialize_schema($db);
professional_initialize_schema($db);
$db->prepare('INSERT INTO users(username,password_hash,display_name,created_at) VALUES(?,?,?,?)')->execute(['fixture','hash','Fixture',now()]);
$db->prepare('INSERT INTO checklists(user_id,title,created_at,updated_at) VALUES(?,?,?,?)')->execute([1,'Fixture',now(),now()]);

import_checklist_text($db,1,1,parse_checklist_text("کارها\n  [x] انجام‌شده\n  [ ] بعدی\n"));
$rows=$db->query('SELECT id,parent_item_id,content,is_done,position FROM checklist_items ORDER BY id')->fetchAll();
if (count($rows)!==3 || (int)$rows[0]['is_done']!==0 ||
    (int)$rows[1]['parent_item_id']!==(int)$rows[0]['id'] ||
    (int)$rows[1]['is_done']!==1 || (int)$rows[2]['position']!==1) {
    throw new RuntimeException('Hierarchy or completion state was not stored correctly');
}

// A failure in the middle must leave all earlier rows from that import rolled back.
$db->exec("CREATE TRIGGER reject_item BEFORE INSERT ON checklist_items WHEN NEW.content='خطا' BEGIN SELECT RAISE(ABORT,'test failure'); END");
try { import_checklist_text($db,1,1,parse_checklist_text("جدید\nخطا\n")); }
catch (PDOException $e) { /* expected */ }
if ((int)$db->query('SELECT COUNT(*) FROM checklist_items')->fetchColumn()!==3 || $db->inTransaction()) {
    throw new RuntimeException('Failed import was not rolled back');
}
try { import_checklist_text($db,2,1,parse_checklist_text("بی‌اجازه\n")); }
catch (InvalidArgumentException $e) { echo "Checklist text import passed\n"; exit(0); }
throw new RuntimeException('Import permitted a different owner');

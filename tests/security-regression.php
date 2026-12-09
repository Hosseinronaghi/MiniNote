<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

error_reporting(E_ALL);
set_error_handler(static function(int $severity,string $message,string $file,int $line): void {
    throw new ErrorException($message,0,$severity,$file,$line);
});

require dirname(__DIR__).'/app/functions.php';
require dirname(__DIR__).'/app/auth.php';
if(!function_exists('mininote_request_is_https')){
    function mininote_request_is_https(array $config): bool {return !empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off';}
}
require dirname(__DIR__).'/app/modules.php';
require dirname(__DIR__).'/app/advanced.php';
require dirname(__DIR__).'/app/public.php';

$checks=0;
$assert=static function(bool $condition,string $message)use(&$checks): void {
    $checks++;
    if(!$condition)throw new RuntimeException($message);
};

$assert(normalize_http_url('example.com/path')==='https://example.com/path','scheme normalization failed');
$assert(normalize_http_url('javascript:alert(1)')==='','javascript URL accepted');
$assert(normalize_http_url("https://example.com/\r\nX-Test: yes")==='','control character accepted');
$assert(normalize_http_url('https://user:pass@example.com/')==='','URL credentials accepted');
$assert(normalize_http_url('https://example.com\\@attacker.test/')==='','backslash host confusion accepted');
$assert(!str_contains(external_url_link_html('javascript:alert(1)'),'href='),'unsafe legacy URL became a link');
$assert(str_contains(external_url_link_html('https://example.com/'),'rel="noopener noreferrer"'),'external link isolation missing');

$unsafe='<p style="color:red">safe</p><a href=javascript:alert(1) onclick="alert(2)">bad</a><img src=x onerror=alert(3)>';
$clean=sanitize_note_html($unsafe);
$assert(!str_contains(strtolower($clean),'javascript:'),'javascript link survived sanitizer');
$assert(!str_contains(strtolower($clean),'onclick'),'event handler survived sanitizer');
$assert(!str_contains(strtolower($clean),'style='),'style attribute survived sanitizer');
$assert(!str_contains(strtolower($clean),'<img'),'disallowed image tag survived sanitizer');
$safe=sanitize_note_html('<a href="https://example.com/a?b=1" onclick="x">link</a>');
$assert(str_contains($safe,'href="https://example.com/a?b=1"'),'safe link was removed');
$assert(str_contains($safe,'rel="noopener noreferrer"'),'safe link isolation missing');

$assert(safe_inline_mime('image/png'),'safe raster image rejected');
$assert(!safe_inline_mime('image/svg+xml'),'SVG allowed inline');
$assert(!safe_inline_mime('text/html'),'HTML allowed inline');
$assert(valid_username('کاربر_01'),'Unicode username rejected');
$assert(!valid_username('../admin'),'unsafe username accepted');
$assert(normalize_jalali_or_gregorian_date('1399/12/30')!=='','valid leap-day rejected');
$assert(normalize_jalali_or_gregorian_date('1400/12/30')==='','invalid Jalali leap-day accepted');
$assert(module_key_for_entity_type('project_stage')==='projects','project-stage module mapping failed');
$assert(module_key_for_entity_type('checklist_item')==='checklists','checklist-item module mapping failed');
$assert(module_key_for_entity_type('unknown')===null,'unknown entity received a module');
$assert(module_key_for_action('link_suggestion_delete')==='feedback','link suggestions bypassed feedback permissions');
$assert(advanced_action_ability('apply_checklist_to_project_stage',[])==='view','applying a checklist incorrectly requires editing its source');
$assert(advanced_action_ability('create_project_from_template',[])==='create','project creation ability mapping failed');

$relDb=new PDO('sqlite::memory:');
$relDb->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$relDb->exec("CREATE TABLE module_settings(module_key TEXT PRIMARY KEY,title TEXT,icon TEXT,enabled INTEGER,menu_visible INTEGER,public_visible INTEGER,searchable INTEGER,admin_only INTEGER,position INTEGER,updated_at TEXT);
CREATE TABLE users(id INTEGER PRIMARY KEY,display_name TEXT,role TEXT,is_active INTEGER);
CREATE TABLE projects(id INTEGER PRIMARY KEY,user_id INTEGER,title TEXT);
CREATE TABLE roles(id INTEGER PRIMARY KEY,role_key TEXT);
CREATE TABLE user_role_map(user_id INTEGER PRIMARY KEY,role_id INTEGER);
CREATE TABLE role_module_permissions(role_id INTEGER,module_key TEXT,can_view INTEGER,can_create INTEGER,can_edit INTEGER,can_delete INTEGER,can_publish INTEGER,PRIMARY KEY(role_id,module_key));
INSERT INTO users VALUES(1,'کاربر یک','user',1),(2,'کاربر دو','user',1);
INSERT INTO projects VALUES(1,1,'پروژه خودی'),(2,2,'پروژه کاربر دیگر');
INSERT INTO roles VALUES(1,'member');
INSERT INTO user_role_map VALUES(1,1);
INSERT INTO role_module_permissions VALUES(1,'projects',1,1,1,0,0);");
$_SESSION['user']=['id'=>1,'role'=>'user','display_name'=>'کاربر یک'];
$assert(custom_section_relation_row($relDb,1,'project',1)!==null,'owned custom relation rejected');
$assert(custom_section_relation_row($relDb,1,'project',2)===null,'cross-user custom relation accepted');
$assert(custom_section_relation_row($relDb,1,'user',2)===null,'member enumerated another account through a user relation');
$assert(custom_section_value_from_post($relDb,1,['key'=>'rel','type'=>'project'],['field'=>['rel'=>2]])===0,'forged custom relation ID stored');
$assert(custom_section_value_from_post($relDb,1,['key'=>'choice','type'=>'select','options'=>['a']],['field'=>['choice'=>'b']])==='','unknown custom select value stored');
$assert(custom_section_value_from_post($relDb,1,['key'=>'date','type'=>'date'],['field'=>['date'=>'2023-02-29']])==='','invalid custom date stored');
$assert(custom_section_value_from_post($relDb,1,['key'=>'number','type'=>'number'],['field'=>['number'=>'1e999']])==='','non-finite custom number stored');

$config=['base_url'=>''];
$_SERVER['HTTPS']='on';$_SERVER['SERVER_NAME']='notes.example.test';$_SERVER['SERVER_PORT']='443';$_SERVER['HTTP_HOST']='attacker.example';$_SERVER['SCRIPT_NAME']='/index.php';
$assert(app_base_url()==='https://notes.example.test','client Host header affected generated base URL');

$passwordHash=password_hash('test-password',PASSWORD_DEFAULT);
$share=['token'=>'share-token','is_active'=>1,'expires_at'=>null,'password_hash'=>$passwordHash];
$_SESSION['share_unlocked']['share-token']=['at'=>time(),'proof'=>hash('sha256','share-token'."\0".$passwordHash)];
$assert(public_share_access_granted($share),'valid share unlock rejected');
$share['password_hash']=password_hash('changed-password',PASSWORD_DEFAULT);
$assert(!public_share_access_granted($share),'old unlock survived share password change');
$share['is_active']=0;
$assert(!public_share_access_granted($share),'disabled share accepted');

restore_error_handler();
fwrite(STDOUT,"security regression checks passed: {$checks}\n");

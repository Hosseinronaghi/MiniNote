<?php
/** MiniNote v1.5.0 — module registry and custom sections. */

function module_builtin_definitions(): array
{
    return [
        'favorites'=>['title'=>'علاقه‌مندی‌ها','icon'=>'↗','page'=>'favorites','position'=>35,'public'=>0,'searchable'=>1],
        'notes'=>['title'=>'یادداشت‌ها','icon'=>'✎','page'=>'notes','position'=>10,'public'=>1,'searchable'=>1],
        'checklists'=>['title'=>'چک‌لیست‌ها','icon'=>'✓','page'=>'checklists','position'=>20,'public'=>0,'searchable'=>1],
        'projects'=>['title'=>'پروژه‌ها','icon'=>'▣','page'=>'projects','position'=>30,'public'=>1,'searchable'=>1],
        'links'=>['title'=>'پیوندها','icon'=>'↗','page'=>'links','position'=>40,'public'=>1,'searchable'=>1],
        'files'=>['title'=>'فایل‌های من','icon'=>'⇩','page'=>'files','position'=>50,'public'=>1,'searchable'=>1],
        'templates'=>['title'=>'ابزارها و قالب‌ها','icon'=>'⌘','page'=>'templates','position'=>60,'public'=>0,'searchable'=>1],
        'feedback'=>['title'=>'پیشنهادها','icon'=>'◇','page'=>'feedback','position'=>70,'public'=>0,'searchable'=>0],
        'archive'=>['title'=>'آرشیو','icon'=>'▤','page'=>'archive','position'=>80,'public'=>0,'searchable'=>0],
        'bulk'=>['title'=>'مدیریت گروهی','icon'=>'☷','page'=>'bulk','position'=>90,'public'=>0,'searchable'=>0],
        'inbox'=>['title'=>'صندوق ورودی','icon'=>'⌁','page'=>'inbox','position'=>12,'public'=>0,'searchable'=>1],
        'calendar'=>['title'=>'تقویم','icon'=>'◫','page'=>'calendar','position'=>15,'public'=>0,'searchable'=>0],
        'activity'=>['title'=>'فعالیت‌ها','icon'=>'◌','page'=>'activity','position'=>95,'public'=>0,'searchable'=>0],
    ];
}

function modules_initialize_schema(PDO $db): void
{
    $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS module_settings (
    module_key TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    icon TEXT NOT NULL DEFAULT '•',
    enabled INTEGER NOT NULL DEFAULT 1,
    menu_visible INTEGER NOT NULL DEFAULT 1,
    public_visible INTEGER NOT NULL DEFAULT 0,
    searchable INTEGER NOT NULL DEFAULT 1,
    admin_only INTEGER NOT NULL DEFAULT 0,
    position INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_module_settings_position ON module_settings(enabled,menu_visible,position,module_key);

CREATE TABLE IF NOT EXISTS custom_sections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    icon TEXT NOT NULL DEFAULT '◆',
    description TEXT NOT NULL DEFAULT '',
    fields_json TEXT NOT NULL DEFAULT '[]',
    enabled INTEGER NOT NULL DEFAULT 1,
    menu_visible INTEGER NOT NULL DEFAULT 1,
    public_visible INTEGER NOT NULL DEFAULT 0,
    searchable INTEGER NOT NULL DEFAULT 1,
    admin_only INTEGER NOT NULL DEFAULT 0,
    position INTEGER NOT NULL DEFAULT 100,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_custom_sections_position ON custom_sections(enabled,menu_visible,position,id);

CREATE TABLE IF NOT EXISTS custom_section_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    section_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    data_json TEXT NOT NULL DEFAULT '{}',
    is_archived INTEGER NOT NULL DEFAULT 0,
    is_public INTEGER NOT NULL DEFAULT 0,
    show_on_home INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(section_id) REFERENCES custom_sections(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_custom_section_items_section ON custom_section_items(section_id,user_id,is_archived,updated_at DESC);
SQL);
    $insert=$db->prepare('INSERT OR IGNORE INTO module_settings(module_key,title,icon,enabled,menu_visible,public_visible,searchable,admin_only,position,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
    sqlite_add_column($db,'custom_section_items','is_public INTEGER NOT NULL DEFAULT 0');
    sqlite_add_column($db,'custom_section_items','show_on_home INTEGER NOT NULL DEFAULT 0');
    foreach(module_builtin_definitions() as$key=>$def){
        $insert->execute([$key,$def['title'],$def['icon'],1,1,(int)$def['public'],(int)$def['searchable'],0,(int)$def['position'],now()]);
    }
}

function module_settings_rows(PDO $db): array
{
    // Request-scoped registry cache. Before v1.5.1 every module visibility check
    // executed its own SELECT, which multiplied queries in menus/search/public pages.
    static $cache=[];
    $oid=spl_object_id($db);
    if(isset($cache[$oid])) return $cache[$oid];
    $rows=[];
    foreach($db->query('SELECT * FROM module_settings ORDER BY position,module_key')?:[] as$r)$rows[(string)$r['module_key']]=$r;
    return $cache[$oid]=$rows;
}

function module_row(PDO $db,string $key): ?array
{
    $rows=module_settings_rows($db);
    return $rows[$key]??null;
}

function module_key_for_page(string $page): ?string
{
    $map=[
        'favorites'=>'favorites','favorite'=>'favorites',
        'notes'=>'notes','note'=>'notes',
        'checklists'=>'checklists','checklist'=>'checklists',
        'projects'=>'projects','project'=>'projects',
        'links'=>'links','link'=>'links','link-cleanup'=>'links',
        'files'=>'files','media-library'=>'files',
        'templates'=>'templates','template'=>'templates',
        'feedback'=>'feedback','archive'=>'archive','bulk'=>'bulk',
        'inbox'=>'inbox','calendar'=>'calendar','activity'=>'activity',
    ];
    return $map[$page]??null;
}

function module_is_enabled(PDO $db,string $key,bool $isAdmin=false): bool
{
    $r=module_row($db,$key);if(!$r)return true;
    if(!(int)$r['enabled'])return false;
    if((int)$r['admin_only']&&!$isAdmin)return false;
    return true;
}

function module_user_can(PDO $db,int $uid,string $key,string $ability='view'): bool
{
    if($uid<1||$key==='')return false;
    return module_is_enabled($db,$key,user_is_admin($db,$uid))
        && advanced_module_can($db,$uid,$key,$ability);
}

function module_key_for_entity_type(string $type): ?string
{
    return match($type){
        'note'=>'notes',
        'checklist','checklist_item'=>'checklists',
        'project','project_stage','project_template_item','project_checklist_item','project_supplement','stage'=>'projects',
        'template','template_stage'=>'templates',
        'link'=>'links',
        'file','user_file','project_file'=>'files',
        'inbox','inbox_item'=>'inbox',
        default=>null,
    };
}

function module_public_enabled(PDO $db,string $key): bool
{
    $r=module_row($db,$key);return !$r || ((int)$r['enabled']===1&&(int)$r['public_visible']===1);
}

function module_navigation(PDO $db,bool $isAdmin,int $uid=0): array
{
    $defs=module_builtin_definitions();$rows=module_settings_rows($db);$out=[];
    foreach($defs as$key=>$def){$r=$rows[$key]??null;if($r&&(!(int)$r['enabled']||!(int)$r['menu_visible']||((int)$r['admin_only']&&!$isAdmin)))continue;if($uid>0&&!advanced_module_can($db,$uid,$key,'view'))continue;$out[]=['key'=>$key,'page'=>$def['page'],'title'=>$r['title']??$def['title'],'icon'=>$r['icon']??$def['icon'],'position'=>(int)($r['position']??$def['position'])];}
    static $customNavCache=[];$oid=spl_object_id($db);
    if(!isset($customNavCache[$oid])){$customNavCache[$oid]=$db->query('SELECT id,title,icon,admin_only,position FROM custom_sections WHERE enabled=1 AND menu_visible=1 ORDER BY position,id')->fetchAll();}
    foreach($customNavCache[$oid] as$r){if((int)$r['admin_only']&&!$isAdmin)continue;$out[]=['key'=>'custom:'.$r['id'],'page'=>'custom-section','section_id'=>(int)$r['id'],'title'=>$r['title'],'icon'=>$r['icon']?:'◆','position'=>(int)$r['position']];}
    usort($out,fn($a,$b)=>$a['position']<=>$b['position'] ?: strcmp($a['title'],$b['title']));return $out;
}

function custom_section(PDO $db,int $id): ?array
{
    $q=$db->prepare('SELECT * FROM custom_sections WHERE id=?');$q->execute([$id]);return $q->fetch()?:null;
}
function custom_section_by_slug(PDO $db,string $slug): ?array
{
    $q=$db->prepare('SELECT * FROM custom_sections WHERE slug=?');$q->execute([$slug]);return $q->fetch()?:null;
}
function custom_section_fields(array $section): array
{
    $v=json_decode((string)($section['fields_json']??'[]'),true);return is_array($v)?array_values(array_filter($v,'is_array')):[];
}
function custom_section_slug(string $value): string
{
    $value=strtolower(trim($value));$value=preg_replace('/[^a-z0-9_-]+/','-',$value)??'';$value=trim($value,'-_');return $value;
}
function custom_section_normalize_fields(array $keys,array $labels,array $types,array $options): array
{
    $allowed=['text','textarea','url','date','number','checkbox','select','file','project','note','checklist','user'];$out=[];$seen=[];
    $count=min(20,max(count($keys),count($labels),count($types)));
    for($i=0;$i<$count;$i++){
        $label=trim((string)($labels[$i]??''));if($label==='')continue;
        $key=custom_section_slug((string)($keys[$i]??''));if($key===''||isset($seen[$key]))$key='field-'.($i+1);$seen[$key]=1;
        $type=(string)($types[$i]??'text');if(!in_array($type,$allowed,true))$type='text';
        $opts=[];if($type==='select')foreach(preg_split('/[\r\n,]+/',(string)($options[$i]??''))?:[] as$o){$o=trim($o);if($o!=='')$opts[]=$o;}
        $out[]=['key'=>$key,'label'=>text_substr($label,0,80),'type'=>$type,'options'=>array_slice(array_values(array_unique($opts)),0,50)];
    }
    return $out;
}
function custom_section_relation_definition(string $type): ?array
{
    return [
      'file'=>['table'=>'user_files','label'=>'original_name','module'=>'files','page'=>'file'],
      'project'=>['table'=>'projects','label'=>'title','module'=>'projects','page'=>'project'],
      'note'=>['table'=>'notes','label'=>'title','module'=>'notes','page'=>'note'],
      'checklist'=>['table'=>'checklists','label'=>'title','module'=>'checklists','page'=>'checklist'],
      'user'=>['table'=>'users','label'=>'display_name','module'=>null,'page'=>null],
    ][$type]??null;
}
function custom_section_relation_rows(PDO $db,int $uid,string $type): array
{
    static $cache=[];$cacheKey=spl_object_id($db).':'.$uid.':'.$type;if(array_key_exists($cacheKey,$cache))return $cache[$cacheKey];
    $d=custom_section_relation_definition($type);if(!$d)return [];
    if($d['module']!==null&&!module_user_can($db,$uid,(string)$d['module'],'view'))return $cache[$cacheKey]=[];
    $table=$d['table'];$label=$d['label'];
    if($type==='user'){$sql='SELECT id,'.$label.' label FROM '.$table.' WHERE is_active=1'.(user_is_admin($db,$uid)?'':' AND id=?').' ORDER BY '.$label.' LIMIT 500';$q=$db->prepare($sql);user_is_admin($db,$uid)?$q->execute():$q->execute([$uid]);}
    else{$q=$db->prepare('SELECT id,'.$label.' label FROM '.$table.' WHERE user_id=? ORDER BY '.$label.' LIMIT 500');$q->execute([$uid]);}
    return $cache[$cacheKey]=$q->fetchAll()?:[];
}
function custom_section_relation_row(PDO $db,int $uid,string $type,int $id): ?array
{
    if($id<=0)return null;static $cache=[];$cacheKey=spl_object_id($db).':'.$uid.':'.$type.':'.$id;if(array_key_exists($cacheKey,$cache))return $cache[$cacheKey];$d=custom_section_relation_definition($type);if(!$d)return $cache[$cacheKey]=null;
    if($d['module']!==null&&!module_user_can($db,$uid,(string)$d['module'],'view'))return $cache[$cacheKey]=null;
    $table=$d['table'];$label=$d['label'];
    if($type==='user'){$sql='SELECT id,'.$label.' label FROM '.$table.' WHERE id=? AND is_active=1'.(user_is_admin($db,$uid)?'':' AND id=?');$q=$db->prepare($sql);$args=user_is_admin($db,$uid)?[$id]:[$id,$uid];}
    else{$q=$db->prepare('SELECT id,'.$label.' label FROM '.$table.' WHERE id=? AND user_id=?');$args=[$id,$uid];}
    $q->execute($args);return $cache[$cacheKey]=$q->fetch()?:null;
}
function custom_section_value_from_post(PDO $db,int $uid,array $field,array $post): mixed
{
    $key=(string)$field['key'];$type=(string)$field['type'];$v=$post['field'][$key]??null;
    if($type==='checkbox')return $v?1:0;
    if($type==='number'){if($v===''||$v===null)return '';$number=(float)$v;return is_finite($number)?$number:'';}
    if($type==='url')return normalize_http_url((string)$v);
    if($type==='date'){$date=trim((string)$v);if($date==='')return '';if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$date,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return '';return $date;}
    if($type==='select'){$value=text_substr(trim((string)$v),0,1000);return in_array($value,array_map('strval',$field['options']??[]),true)?$value:'';}
    if(in_array($type,['file','project','note','checklist','user'],true)){$id=max(0,(int)$v);return custom_section_relation_row($db,$uid,$type,$id)?$id:0;}
    return text_substr(trim((string)$v),0,$type==='textarea'?5000:1000);
}
function custom_section_value_html(PDO $db,int $uid,array $field,mixed $value): string
{
    $type=(string)($field['type']??'text');
    if($type==='checkbox')return $value?'بله':'';
    if($value===''||$value===null)return '';
    if($type==='url')return external_url_link_html((string)$value);
    if(in_array($type,['file','project','note','checklist','user'],true)){
        $id=max(0,(int)$value);$row=custom_section_relation_row($db,$uid,$type,$id);if(!$row)return '';$label=e((string)$row['label']);
        if($type==='file')return '<a href="download.php?source=library&amp;id='.$id.'">'. $label .'</a>';
        $d=custom_section_relation_definition($type);return !empty($d['page'])?'<a href="'.e(url((string)$d['page'],['id'=>$id])).'">'.$label.'</a>':$label;
    }
    return nl2br(e((string)$value));
}

function module_key_for_action(string $action): ?string
{
    if($action==='')return null;
    if(str_starts_with($action,'favorite_'))return 'favorites';
    if(str_starts_with($action,'link_suggestion_'))return 'feedback';
    if(str_contains($action,'note_category')||str_contains($action,'note_media')||preg_match('/(^|_)note($|_)/',$action))return 'notes';
    if(str_contains($action,'checklist'))return 'checklists';
    if(str_contains($action,'project')||str_contains($action,'stage_comment')||str_contains($action,'supplement'))return 'projects';
    if(str_contains($action,'template'))return 'templates';
    if(str_contains($action,'link'))return 'links';
    if(preg_match('/(^|_)file($|_)/',$action))return 'files';
    if(str_contains($action,'feedback'))return 'feedback';
    if(str_contains($action,'inbox'))return 'inbox';
    return null;
}

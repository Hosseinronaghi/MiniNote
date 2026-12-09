<?php
// Keep PDO aware of the transaction while reserving the SQLite writer lock
// before reads that decide whether an administrator/item may be changed.
function db_begin_write_transaction(PDO $db): void
{
    $db->beginTransaction();
    try{$db->exec('UPDATE users SET id=id WHERE 0');}
    catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function db(string $path): PDO
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $mode=strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
    if($mode!=='wal')$pdo->query('PRAGMA journal_mode = WAL')->fetchColumn();
    $pdo->exec('PRAGMA synchronous = NORMAL');
    if (is_file($path)) @chmod($path, 0600);
    return $pdo;
}

function sqlite_has_column(PDO $db, string $table, string $column): bool
{
    $stmt = $db->query('PRAGMA table_info(' . $table . ')');
    foreach ($stmt ?: [] as $row) {
        if (($row['name'] ?? '') === $column) return true;
    }
    return false;
}

function sqlite_add_column(PDO $db, string $table, string $definition): void
{
    $parts = preg_split('/\s+/', trim($definition), 2);
    $column = $parts[0] ?? '';
    if ($column !== '' && !sqlite_has_column($db, $table, $column)) {
        $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $definition);
    }
}

function initialize_schema(PDO $db): void
{
    $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    display_name TEXT NOT NULL,
    created_at TEXT NOT NULL,
    last_login_at TEXT NULL,
    role TEXT NOT NULL DEFAULT 'user',
    is_active INTEGER NOT NULL DEFAULT 1,
    session_version INTEGER NOT NULL DEFAULT 1,
    updated_at TEXT NULL
);

CREATE TABLE IF NOT EXISTS security_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    action TEXT NOT NULL,
    subject_hash TEXT NOT NULL,
    ip_hash TEXT NOT NULL,
    succeeded INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_security_attempt_subject ON security_attempts(action,subject_hash,succeeded,created_at DESC);
CREATE INDEX IF NOT EXISTS idx_security_attempt_ip ON security_attempts(action,ip_hash,succeeded,created_at DESC);

CREATE TABLE IF NOT EXISTS notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL DEFAULT '',
    category TEXT NOT NULL DEFAULT 'عمومی',
    is_pinned INTEGER NOT NULL DEFAULT 0,
    is_archived INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_notes_user_updated ON notes(user_id, updated_at DESC);



CREATE TABLE IF NOT EXISTS note_categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    is_archived INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE(user_id,name)
);
CREATE INDEX IF NOT EXISTS idx_note_categories_user ON note_categories(user_id,is_archived,position,name);

CREATE TABLE IF NOT EXISTS note_media (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    note_id INTEGER NOT NULL,
    user_file_id INTEGER NULL,
    public_filename TEXT NOT NULL DEFAULT '',
    media_type TEXT NOT NULL DEFAULT 'file',
    caption TEXT NOT NULL DEFAULT '',
    position INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    FOREIGN KEY(note_id) REFERENCES notes(id) ON DELETE CASCADE,
    FOREIGN KEY(user_file_id) REFERENCES user_files(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_note_media_note ON note_media(note_id,position,id);

CREATE TABLE IF NOT EXISTS checklists (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    is_archived INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    completed_at TEXT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS checklist_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    checklist_id INTEGER NOT NULL,
    parent_item_id INTEGER NULL,
    content TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    link_url TEXT NOT NULL DEFAULT '',
    is_done INTEGER NOT NULL DEFAULT 0,
    completed_at TEXT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
    FOREIGN KEY(parent_item_id) REFERENCES checklist_items(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_checklist_items_list ON checklist_items(checklist_id, parent_item_id, position, id);

CREATE TABLE IF NOT EXISTS projects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    category TEXT NOT NULL DEFAULT 'عمومی',
    project_type TEXT NOT NULL DEFAULT 'other',
    project_url TEXT NOT NULL DEFAULT '',
    admin_url TEXT NOT NULL DEFAULT '',
    repository_url TEXT NOT NULL DEFAULT '',
    current_version TEXT NOT NULL DEFAULT '',
    tech_stack TEXT NOT NULL DEFAULT '',
    client_name TEXT NOT NULL DEFAULT '',
    tags TEXT NOT NULL DEFAULT '',
    start_date TEXT NOT NULL DEFAULT '',
    due_date TEXT NOT NULL DEFAULT '',
    priority TEXT NOT NULL DEFAULT 'normal',
    status TEXT NOT NULL DEFAULT 'active',
    is_archived INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS project_stages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    parent_stage_id INTEGER NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    link_url TEXT NOT NULL DEFAULT '',
    is_done INTEGER NOT NULL DEFAULT 0,
    completed_at TEXT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(parent_stage_id) REFERENCES project_stages(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_project_stages_project ON project_stages(project_id, parent_stage_id, position, id);

CREATE TABLE IF NOT EXISTS project_stage_note_links (
    project_id INTEGER NOT NULL,
    stage_id INTEGER NOT NULL,
    note_id INTEGER NOT NULL,
    show_public INTEGER NOT NULL DEFAULT 0,
    position INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY(stage_id,note_id),
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
    FOREIGN KEY(note_id) REFERENCES notes(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_project_stage_note_links_stage ON project_stage_note_links(stage_id,position,note_id);

CREATE TABLE IF NOT EXISTS project_supplemental_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    stage_id INTEGER NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL DEFAULT '',
    link_url TEXT NOT NULL DEFAULT '',
    show_public INTEGER NOT NULL DEFAULT 0,
    position INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_project_supplemental_notes_project ON project_supplemental_notes(project_id, stage_id, position, id);

CREATE TABLE IF NOT EXISTS project_stage_comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    stage_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    sender_name TEXT NOT NULL DEFAULT '',
    contact TEXT NOT NULL DEFAULT '',
    message TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    ip_hash TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_project_stage_comments_stage ON project_stage_comments(stage_id,status,id DESC);
CREATE INDEX IF NOT EXISTS idx_project_stage_comments_user ON project_stage_comments(user_id,status,id DESC);


CREATE TABLE IF NOT EXISTS project_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    original_name TEXT NOT NULL,
    stored_name TEXT NOT NULL UNIQUE,
    file_size INTEGER NOT NULL DEFAULT 0,
    file_ext TEXT NOT NULL DEFAULT '',
    mime_type TEXT NOT NULL DEFAULT 'application/octet-stream',
    version_label TEXT NOT NULL DEFAULT '',
    note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_project_files_project ON project_files(project_id, created_at DESC, id DESC);

CREATE TABLE IF NOT EXISTS user_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    original_name TEXT NOT NULL,
    stored_name TEXT NOT NULL UNIQUE,
    file_size INTEGER NOT NULL DEFAULT 0,
    file_ext TEXT NOT NULL DEFAULT '',
    mime_type TEXT NOT NULL DEFAULT 'application/octet-stream',
    note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_user_files_user ON user_files(user_id, created_at DESC, id DESC);

CREATE TABLE IF NOT EXISTS links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    url TEXT NOT NULL,
    normalized_url TEXT NOT NULL DEFAULT '',
    link_type TEXT NOT NULL DEFAULT 'website',
    folder TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    favicon_url TEXT NOT NULL DEFAULT '',
    is_favorite INTEGER NOT NULL DEFAULT 0,
    click_count INTEGER NOT NULL DEFAULT 0,
    last_opened_at TEXT NULL,
    source TEXT NOT NULL DEFAULT '',
    source_folder TEXT NOT NULL DEFAULT '',
    source_guid TEXT NOT NULL DEFAULT '',
    source_added_at TEXT NULL,
    source_modified_at TEXT NULL,
    imported_at TEXT NULL,
    health_status TEXT NOT NULL DEFAULT 'unknown',
    http_status INTEGER NULL,
    final_url TEXT NOT NULL DEFAULT '',
    last_checked_at TEXT NULL,
    failure_count INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_links_user_updated ON links(user_id, is_favorite DESC, updated_at DESC);
CREATE INDEX IF NOT EXISTS idx_links_user_folder ON links(user_id, folder, title);

CREATE TABLE IF NOT EXISTS link_type_definitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    type_key TEXT NOT NULL,
    label TEXT NOT NULL,
    icon TEXT NOT NULL DEFAULT '◇',
    is_system INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    UNIQUE(user_id, type_key)
);

CREATE TABLE IF NOT EXISTS link_folder_definitions (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0, is_archived INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE, UNIQUE(user_id,name)
);
CREATE INDEX IF NOT EXISTS idx_link_folder_defs_user ON link_folder_definitions(user_id,is_archived,position,name);

CREATE TABLE IF NOT EXISTS link_tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    created_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE(user_id, name)
);

CREATE TABLE IF NOT EXISTS link_tag_map (
    link_id INTEGER NOT NULL,
    tag_id INTEGER NOT NULL,
    PRIMARY KEY(link_id, tag_id),
    FOREIGN KEY(link_id) REFERENCES links(id) ON DELETE CASCADE,
    FOREIGN KEY(tag_id) REFERENCES link_tags(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS link_health_checks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    link_id INTEGER NOT NULL,
    status TEXT NOT NULL,
    http_status INTEGER NOT NULL DEFAULT 0,
    final_url TEXT NOT NULL DEFAULT '',
    error TEXT NOT NULL DEFAULT '',
    checked_at TEXT NOT NULL,
    FOREIGN KEY(link_id) REFERENCES links(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_link_health_checks_link ON link_health_checks(link_id, id DESC);

CREATE TABLE IF NOT EXISTS workflow_templates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS workflow_template_stages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    template_id INTEGER NOT NULL,
    parent_stage_id INTEGER NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    link_url TEXT NOT NULL DEFAULT '',
    position INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_template_stages_template ON workflow_template_stages(template_id, parent_stage_id, position, id);
CREATE TABLE IF NOT EXISTS project_stage_template_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    stage_id INTEGER NOT NULL,
    template_id INTEGER NOT NULL,
    template_stage_id INTEGER NULL,
    parent_template_stage_id INTEGER NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    link_url TEXT NOT NULL DEFAULT '',
    position INTEGER NOT NULL DEFAULT 0,
    is_done INTEGER NOT NULL DEFAULT 0,
    completed_at TEXT NULL,
    sync_enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
    FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE,
    FOREIGN KEY(template_stage_id) REFERENCES workflow_template_stages(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_stage_template_items_stage ON project_stage_template_items(stage_id,position,id);
CREATE TABLE IF NOT EXISTS project_stage_template_links (
    project_id INTEGER NOT NULL,
    stage_id INTEGER PRIMARY KEY,
    template_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
    FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_project_stage_template_links_template ON project_stage_template_links(template_id,stage_id);

CREATE TABLE IF NOT EXISTS project_stage_checklist_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    stage_id INTEGER NOT NULL,
    checklist_id INTEGER NOT NULL,
    checklist_item_id INTEGER NULL,
    parent_checklist_item_id INTEGER NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    link_url TEXT NOT NULL DEFAULT '',
    position INTEGER NOT NULL DEFAULT 0,
    is_done INTEGER NOT NULL DEFAULT 0,
    completed_at TEXT NULL,
    sync_enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,
    FOREIGN KEY(checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,
    FOREIGN KEY(checklist_item_id) REFERENCES checklist_items(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_stage_checklist_items_stage ON project_stage_checklist_items(stage_id,position,id);
CREATE TABLE IF NOT EXISTS project_stage_checklist_links (
    project_id INTEGER NOT NULL, stage_id INTEGER PRIMARY KEY, checklist_id INTEGER NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
    FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE, FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE, FOREIGN KEY(checklist_id) REFERENCES checklists(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_stage_checklist_links_checklist ON project_stage_checklist_links(checklist_id,stage_id);

CREATE TABLE IF NOT EXISTS template_file_links (
    template_id INTEGER NOT NULL,
    file_id INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY(template_id,file_id),
    FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE,
    FOREIGN KEY(file_id) REFERENCES user_files(id) ON DELETE CASCADE
);


CREATE TABLE IF NOT EXISTS entity_media_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    file_id INTEGER NOT NULL,
    display_mode TEXT NOT NULL DEFAULT 'auto',
    caption TEXT NOT NULL DEFAULT '',
    position INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    access_scope TEXT NOT NULL DEFAULT 'inherit',
    access_token TEXT NOT NULL DEFAULT '',
    FOREIGN KEY(file_id) REFERENCES user_files(id) ON DELETE CASCADE,
    UNIQUE(entity_type,entity_id,file_id)
);
CREATE INDEX IF NOT EXISTS idx_entity_media_entity ON entity_media_links(entity_type,entity_id,position,id);
CREATE INDEX IF NOT EXISTS idx_entity_media_file ON entity_media_links(file_id);

CREATE TABLE IF NOT EXISTS public_shares (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    token TEXT NOT NULL UNIQUE,
    is_active INTEGER NOT NULL DEFAULT 0,
    expires_at TEXT NULL,
    allow_feedback INTEGER NOT NULL DEFAULT 0,
    view_count INTEGER NOT NULL DEFAULT 0,
    last_viewed_at TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE(user_id, entity_type, entity_id)
);
CREATE INDEX IF NOT EXISTS idx_public_shares_token ON public_shares(token, is_active);


CREATE TABLE IF NOT EXISTS public_listings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    public_slug TEXT NOT NULL,
    private_override INTEGER NOT NULL DEFAULT 0,
    is_public INTEGER NOT NULL DEFAULT 0,
    show_on_home INTEGER NOT NULL DEFAULT 0,
    allow_feedback INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE(user_id, entity_type, entity_id),
    UNIQUE(entity_type, public_slug)
);
CREATE INDEX IF NOT EXISTS idx_public_listings_public ON public_listings(entity_type,is_public,show_on_home,updated_at DESC);

CREATE TABLE IF NOT EXISTS public_feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    source TEXT NOT NULL DEFAULT 'public',
    source_ref TEXT NOT NULL DEFAULT '',
    sender_name TEXT NOT NULL DEFAULT '',
    contact TEXT NOT NULL DEFAULT '',
    message TEXT NOT NULL,
    related_url TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'new',
    ip_hash TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_public_feedback_user ON public_feedback(user_id,status,id DESC);
CREATE INDEX IF NOT EXISTS idx_public_feedback_rate ON public_feedback(ip_hash,created_at DESC);

CREATE TABLE IF NOT EXISTS public_link_suggestions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    url TEXT NOT NULL,
    normalized_url TEXT NOT NULL DEFAULT '',
    title TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    link_type TEXT NOT NULL DEFAULT 'website',
    folder TEXT NOT NULL DEFAULT '',
    tags TEXT NOT NULL DEFAULT '',
    favicon_url TEXT NOT NULL DEFAULT '',
    sender_name TEXT NOT NULL DEFAULT '',
    contact TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'new',
    registered_link_id INTEGER NULL,
    ip_hash TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(registered_link_id) REFERENCES links(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_public_link_suggestions_user ON public_link_suggestions(user_id,status,id DESC);
CREATE INDEX IF NOT EXISTS idx_public_link_suggestions_rate ON public_link_suggestions(ip_hash,created_at DESC);

CREATE TABLE IF NOT EXISTS public_section_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    entity_type TEXT NOT NULL,
    publish_mode TEXT NOT NULL DEFAULT 'individual',
    show_on_home INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE(user_id, entity_type)
);

CREATE TABLE IF NOT EXISTS public_section_categories (
    user_id INTEGER NOT NULL,
    entity_type TEXT NOT NULL,
    category_key TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY(user_id, entity_type, category_key),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_public_section_categories ON public_section_categories(user_id,entity_type,category_key);

SQL);
    // v1.6.2 — password changes and administrator resets revoke older sessions.
    sqlite_add_column($db, 'users', "session_version INTEGER NOT NULL DEFAULT 1");

    // v1.4.1 — multi-user administration. The oldest existing account becomes admin on upgrade.
    sqlite_add_column($db, 'users', "role TEXT NOT NULL DEFAULT 'user'");
    sqlite_add_column($db, 'users', "is_active INTEGER NOT NULL DEFAULT 1");
    sqlite_add_column($db, 'users', "updated_at TEXT NULL");
    $db->exec("UPDATE users SET role='admin' WHERE id=(SELECT MIN(id) FROM users) AND NOT EXISTS(SELECT 1 FROM users WHERE role='admin')");
    $db->exec("UPDATE users SET is_active=1 WHERE is_active IS NULL");
    $db->exec("UPDATE users SET updated_at=created_at WHERE updated_at IS NULL");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_users_role_active ON users(role,is_active,id)');

    // Safe, idempotent upgrades for databases created by v1.0.x.
    sqlite_add_column($db, 'checklist_items', "link_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "project_type TEXT NOT NULL DEFAULT 'other'");
    sqlite_add_column($db, 'projects', "project_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "admin_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "repository_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "current_version TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "tech_stack TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "client_name TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "tags TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "start_date TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "due_date TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'projects', "priority TEXT NOT NULL DEFAULT 'normal'");
    sqlite_add_column($db, 'project_stages', "link_url TEXT NOT NULL DEFAULT ''");
    // v1.2.14 — reminders belong to real items, never as standalone records.
    sqlite_add_column($db, 'projects', "reminder_at TEXT NULL");
    sqlite_add_column($db, 'project_stages', "reminder_at TEXT NULL");
    sqlite_add_column($db, 'checklists', "reminder_at TEXT NULL");
    sqlite_add_column($db, 'checklist_items', "reminder_at TEXT NULL");
    // v1.2.9 — checklist completion timestamps and public sharing.
    sqlite_add_column($db, 'checklists', "completed_at TEXT NULL");
    sqlite_add_column($db, 'checklist_items', "completed_at TEXT NULL");
    $db->exec("UPDATE checklist_items SET completed_at=updated_at WHERE is_done=1 AND completed_at IS NULL");
    $db->exec("UPDATE checklists SET completed_at=updated_at WHERE completed_at IS NULL AND EXISTS(SELECT 1 FROM checklist_items ci WHERE ci.checklist_id=checklists.id) AND NOT EXISTS(SELECT 1 FROM checklist_items ci WHERE ci.checklist_id=checklists.id AND ci.is_done=0)");



    // v1.2.18 — final public UX: stage comments and file publishing.
    sqlite_add_column($db, 'projects', "allow_stage_comments INTEGER NOT NULL DEFAULT 0");
    sqlite_add_column($db, 'project_stages', "allow_comments INTEGER NULL");
    sqlite_add_column($db, 'project_files', "visibility TEXT NOT NULL DEFAULT 'private'");
    sqlite_add_column($db, 'project_files', "share_token TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'project_files', "show_in_public_files INTEGER NOT NULL DEFAULT 0");
    sqlite_add_column($db, 'user_files', "visibility TEXT NOT NULL DEFAULT 'private'");
    sqlite_add_column($db, 'user_files', "share_token TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'user_files', "show_in_public_files INTEGER NOT NULL DEFAULT 0");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_project_files_visibility ON project_files(visibility,show_in_public_files,created_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_user_files_visibility ON user_files(visibility,show_in_public_files,created_at DESC)');

    // v1.2.16 — managed files library and richer project-file metadata.
    sqlite_add_column($db, 'project_files', "file_ext TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'project_files', "mime_type TEXT NOT NULL DEFAULT 'application/octet-stream'");
    $extRows=$db->query("SELECT id,original_name FROM project_files WHERE file_ext IS NULL OR file_ext=''");
    $extUpdate=$db->prepare('UPDATE project_files SET file_ext=? WHERE id=?');
    foreach($extRows ?: [] as $er){$ext=strtolower((string)pathinfo((string)$er['original_name'],PATHINFO_EXTENSION));if($ext!=='')$extUpdate->execute([$ext,(int)$er['id']]);}

    sqlite_add_column($db, 'links', "favicon_url TEXT NOT NULL DEFAULT ''");

    // v1.2.13 — categories and section-level public publishing.
    sqlite_add_column($db, 'notes', "category TEXT NOT NULL DEFAULT 'عمومی'");
    sqlite_add_column($db, 'projects', "category TEXT NOT NULL DEFAULT 'عمومی'");
    $db->exec("UPDATE notes SET category='عمومی' WHERE category IS NULL OR trim(category)=''");
    $db->exec("UPDATE projects SET category='عمومی' WHERE category IS NULL OR trim(category)=''");

    // v1.2.12 — public landing/listings and optional visitor feedback.
    sqlite_add_column($db, 'public_shares', "allow_feedback INTEGER NOT NULL DEFAULT 0");

    // v1.2.8 — editable template stages carry the same useful fields as project stages.
    sqlite_add_column($db, 'workflow_template_stages', "description TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'workflow_template_stages', "link_url TEXT NOT NULL DEFAULT ''");

    // v1.2.24 — completion timestamp for project stages.
    sqlite_add_column($db, 'project_stages', "completed_at TEXT NULL");
    $db->exec("UPDATE project_stages SET completed_at=updated_at WHERE is_done=1 AND completed_at IS NULL");


    // v1.2.38 — nested workflow-template stages and hierarchical synced template items.
    sqlite_add_column($db, 'workflow_template_stages', "parent_stage_id INTEGER NULL");
    sqlite_add_column($db, 'project_stage_template_items', "parent_template_stage_id INTEGER NULL");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_template_stages_parent ON workflow_template_stages(template_id,parent_stage_id,position,id)');

    // v1.2.35 — nested project stages and note references on stages.
    sqlite_add_column($db, 'project_stages', "parent_stage_id INTEGER NULL");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_project_stages_parent ON project_stages(project_id,parent_stage_id,position,id)');
    $db->exec("CREATE TABLE IF NOT EXISTS project_stage_note_links (project_id INTEGER NOT NULL,stage_id INTEGER NOT NULL,note_id INTEGER NOT NULL,show_public INTEGER NOT NULL DEFAULT 0,position INTEGER NOT NULL DEFAULT 0,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,PRIMARY KEY(stage_id,note_id),FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,FOREIGN KEY(note_id) REFERENCES notes(id) ON DELETE CASCADE)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_project_stage_note_links_stage ON project_stage_note_links(stage_id,position,note_id)');

    // v1.2.19 — linked checklists/templates, editable note categories and note media.
    sqlite_add_column($db, 'checklists', "project_id INTEGER NULL");
    sqlite_add_column($db, 'checklists', "subject TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'workflow_templates', "project_id INTEGER NULL");
    sqlite_add_column($db, 'workflow_templates', "template_mode TEXT NOT NULL DEFAULT 'stages'");
    sqlite_add_column($db, 'workflow_template_stages', "is_done INTEGER NOT NULL DEFAULT 0");
    sqlite_add_column($db, 'workflow_template_stages', "completed_at TEXT NULL");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_checklists_project ON checklists(project_id,updated_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_templates_project ON workflow_templates(project_id,updated_at DESC)');
    $db->exec("CREATE TABLE IF NOT EXISTS project_stage_template_items (id INTEGER PRIMARY KEY AUTOINCREMENT,project_id INTEGER NOT NULL,stage_id INTEGER NOT NULL,template_id INTEGER NOT NULL,template_stage_id INTEGER NULL,title TEXT NOT NULL,description TEXT NOT NULL DEFAULT '',link_url TEXT NOT NULL DEFAULT '',position INTEGER NOT NULL DEFAULT 0,is_done INTEGER NOT NULL DEFAULT 0,completed_at TEXT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE,FOREIGN KEY(template_stage_id) REFERENCES workflow_template_stages(id) ON DELETE SET NULL)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_stage_template_items_stage ON project_stage_template_items(stage_id,position,id)');
    // v1.2.28 — persistent mapping between a project stage and its applied template.
    $db->exec("CREATE TABLE IF NOT EXISTS project_stage_template_links (project_id INTEGER NOT NULL,stage_id INTEGER PRIMARY KEY,template_id INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_project_stage_template_links_template ON project_stage_template_links(template_id,stage_id)');
    $db->exec("INSERT OR IGNORE INTO project_stage_template_links(project_id,stage_id,template_id,created_at,updated_at) SELECT project_id,stage_id,template_id,MIN(created_at),MAX(updated_at) FROM project_stage_template_items GROUP BY project_id,stage_id,template_id");
    // v1.2.25 — template items stay live-synced with their source until explicitly detached.
    sqlite_add_column($db, 'project_stage_template_items', "sync_enabled INTEGER NOT NULL DEFAULT 1");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_stage_template_items_source ON project_stage_template_items(template_stage_id,sync_enabled)');
    $syncRows=$db->query("SELECT psi.id,wts.title,wts.description,wts.link_url,wts.position,wts.is_done,wts.completed_at FROM project_stage_template_items psi JOIN workflow_template_stages wts ON wts.id=psi.template_stage_id WHERE psi.sync_enabled=1");
    $syncUp=$db->prepare('UPDATE project_stage_template_items SET title=?,description=?,link_url=?,position=?,is_done=?,completed_at=?,updated_at=? WHERE id=?');
    foreach($syncRows ?: [] as $sr){$syncUp->execute([$sr['title'],$sr['description']??'',$sr['link_url']??'',(int)$sr['position'],(int)$sr['is_done'],$sr['completed_at']??null,now(),(int)$sr['id']]);}
    $db->exec("CREATE TABLE IF NOT EXISTS project_stage_checklist_items (id INTEGER PRIMARY KEY AUTOINCREMENT,project_id INTEGER NOT NULL,stage_id INTEGER NOT NULL,checklist_id INTEGER NOT NULL,checklist_item_id INTEGER NULL,title TEXT NOT NULL,position INTEGER NOT NULL DEFAULT 0,is_done INTEGER NOT NULL DEFAULT 0,completed_at TEXT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,FOREIGN KEY(checklist_id) REFERENCES checklists(id) ON DELETE CASCADE,FOREIGN KEY(checklist_item_id) REFERENCES checklist_items(id) ON DELETE SET NULL)");
    // v1.2.39 — nested checklist items, mirrored live into project-stage checklist applications.
    sqlite_add_column($db,'checklist_items',"parent_item_id INTEGER NULL");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_checklist_items_parent ON checklist_items(checklist_id,parent_item_id,position,id)');
    sqlite_add_column($db,'project_stage_checklist_items',"parent_checklist_item_id INTEGER NULL");

    // v1.2.29
    sqlite_add_column($db,'checklist_items',"description TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db,'project_stage_checklist_items',"description TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db,'project_stage_checklist_items',"link_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db,'project_stage_checklist_items',"sync_enabled INTEGER NOT NULL DEFAULT 1");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_stage_checklist_items_source ON project_stage_checklist_items(checklist_item_id,sync_enabled)');
    $db->exec("CREATE TABLE IF NOT EXISTS project_stage_checklist_links (project_id INTEGER NOT NULL,stage_id INTEGER PRIMARY KEY,checklist_id INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE,FOREIGN KEY(stage_id) REFERENCES project_stages(id) ON DELETE CASCADE,FOREIGN KEY(checklist_id) REFERENCES checklists(id) ON DELETE CASCADE)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_stage_checklist_links_checklist ON project_stage_checklist_links(checklist_id,stage_id)');
    $db->exec("INSERT OR IGNORE INTO project_stage_checklist_links(project_id,stage_id,checklist_id,created_at,updated_at) SELECT project_id,stage_id,checklist_id,MIN(created_at),MAX(updated_at) FROM project_stage_checklist_items GROUP BY project_id,stage_id,checklist_id");
    $db->exec("CREATE TABLE IF NOT EXISTS link_folder_definitions (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,name TEXT NOT NULL,position INTEGER NOT NULL DEFAULT 0,is_archived INTEGER NOT NULL DEFAULT 0,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,UNIQUE(user_id,name))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_link_folder_defs_user ON link_folder_definitions(user_id,is_archived,position,name)');
    $db->exec("INSERT OR IGNORE INTO link_folder_definitions(user_id,name,position,is_archived,created_at,updated_at) SELECT user_id,folder,0,0,MIN(created_at),MAX(updated_at) FROM links WHERE TRIM(folder)<>'' GROUP BY user_id,folder");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_stage_checklist_items_stage ON project_stage_checklist_items(stage_id,position,id)');
    $db->exec('CREATE TABLE IF NOT EXISTS template_file_links (template_id INTEGER NOT NULL,file_id INTEGER NOT NULL,created_at TEXT NOT NULL,PRIMARY KEY(template_id,file_id),FOREIGN KEY(template_id) REFERENCES workflow_templates(id) ON DELETE CASCADE,FOREIGN KEY(file_id) REFERENCES user_files(id) ON DELETE CASCADE)');
    // v1.2.30 unified media references.
    $db->exec("CREATE TABLE IF NOT EXISTS entity_media_links (id INTEGER PRIMARY KEY AUTOINCREMENT,entity_type TEXT NOT NULL,entity_id INTEGER NOT NULL,file_id INTEGER NOT NULL,display_mode TEXT NOT NULL DEFAULT 'auto',caption TEXT NOT NULL DEFAULT '',position INTEGER NOT NULL DEFAULT 0,created_at TEXT NOT NULL,updated_at TEXT NOT NULL,FOREIGN KEY(file_id) REFERENCES user_files(id) ON DELETE CASCADE,UNIQUE(entity_type,entity_id,file_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_entity_media_entity ON entity_media_links(entity_type,entity_id,position,id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_entity_media_file ON entity_media_links(file_id)');
    // v1.2.31 — media access follows the containing public/share entity by default.
    sqlite_add_column($db, 'entity_media_links', "access_scope TEXT NOT NULL DEFAULT 'inherit'");
    sqlite_add_column($db, 'entity_media_links', "access_token TEXT NOT NULL DEFAULT ''");
    $missingMediaTokens=$db->query("SELECT id FROM entity_media_links WHERE access_token IS NULL OR access_token=''");
    $setMediaToken=$db->prepare('UPDATE entity_media_links SET access_token=? WHERE id=?');
    foreach($missingMediaTokens ?: [] as $mr){$setMediaToken->execute([bin2hex(random_bytes(24)),(int)$mr['id']]);}
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_entity_media_access_token ON entity_media_links(access_token)');


    // v1.4.0 weighted progress.
    sqlite_add_column($db, 'project_stages', "weight REAL NOT NULL DEFAULT 1");

    // v1.2 link intelligence / browser import / usage analytics.
    sqlite_add_column($db, 'links', "normalized_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'links', "click_count INTEGER NOT NULL DEFAULT 0");
    sqlite_add_column($db, 'links', "last_opened_at TEXT NULL");
    sqlite_add_column($db, 'links', "source TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'links', "source_folder TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'links', "source_guid TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'links', "source_added_at TEXT NULL");
    sqlite_add_column($db, 'links', "source_modified_at TEXT NULL");
    sqlite_add_column($db, 'links', "imported_at TEXT NULL");
    sqlite_add_column($db, 'links', "health_status TEXT NOT NULL DEFAULT 'unknown'");
    sqlite_add_column($db, 'links', "http_status INTEGER NULL");
    sqlite_add_column($db, 'links', "final_url TEXT NOT NULL DEFAULT ''");
    sqlite_add_column($db, 'links', "last_checked_at TEXT NULL");
    sqlite_add_column($db, 'links', "failure_count INTEGER NOT NULL DEFAULT 0");
    sqlite_add_column($db, 'links', "last_error TEXT NOT NULL DEFAULT ''");

    $db->exec('CREATE INDEX IF NOT EXISTS idx_links_user_normalized ON links(user_id, normalized_url)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_links_user_opened ON links(user_id, last_opened_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_links_user_clicks ON links(user_id, click_count DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_links_user_health ON links(user_id, health_status, last_checked_at)');

    // v1.6.7 (schema 164) — cover the most frequent list queries (user scope + recency).
    $db->exec('CREATE INDEX IF NOT EXISTS idx_projects_user_list ON projects(user_id, is_archived, updated_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_checklists_user_list ON checklists(user_id, is_archived, updated_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_templates_user_updated ON workflow_templates(user_id, updated_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_link_tag_map_tag ON link_tag_map(tag_id, link_id)');
}

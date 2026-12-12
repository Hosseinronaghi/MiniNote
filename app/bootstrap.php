<?php
$config = require __DIR__ . '/../config.php';
if (!is_array($config)) throw new RuntimeException('config.php must return an array.');

// Updates deliberately preserve config.php. Supply defaults for keys introduced
// by newer releases so an older local configuration remains upgrade-compatible.
$appRoot = dirname(__DIR__);
$dataPath = rtrim((string)($config['data_path'] ?? dirname($appRoot).'/mininote-data'), '/\\');
$config += [
    'app_name' => 'دفتر من',
    'timezone' => 'Asia/Tehran',
    'data_path' => $dataPath,
    'db_path' => $dataPath.'/database/app.sqlite',
    'upload_path' => $dataPath.'/uploads/projects',
    'chunk_path' => $dataPath.'/temp/chunks',
    'backup_path' => $dataPath.'/backups',
    'log_path' => $dataPath.'/logs',
    'public_file_path' => $dataPath.'/public-files',
    'plugin_path' => $dataPath.'/plugins',
    'legacy_storage_path' => $appRoot.'/storage',
    'legacy_public_file_path' => $appRoot.'/files-storage',
    'legacy_plugin_path' => $appRoot.'/plugins',
    'base_url' => '',
    'trust_proxy_headers' => false,
    'trusted_proxies' => [],
    'setup_token' => '',
    'max_project_zip_mb' => 100,
    'max_project_file_mb' => 100,
    'max_library_file_mb' => 100,
    'max_bookmarks_file_mb' => 16,
    'link_health_batch' => 10,
    'link_health_timeout' => 6,
    'work_friendly_urls' => filter_var((getenv('MININOTE_WORK_FRIENDLY_URLS')===false ? 'true' : getenv('MININOTE_WORK_FRIENDLY_URLS')), FILTER_VALIDATE_BOOLEAN),
    'session_name' => 'mininote_session',
];

function mininote_request_is_https(array $config): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    $canonical=parse_url((string)($config['base_url']??''));
    if(is_array($canonical)&&strtolower((string)($canonical['scheme']??''))==='https'&&!empty($canonical['host']))return true;
    if (!mininote_trusted_proxy($config,(string)($_SERVER['REMOTE_ADDR']??''))) return false;
    $forwarded = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
    return $forwarded === 'https';
}

function mininote_session_cookie_path(array $config): string
{
    $canonical=parse_url((string)($config['base_url']??''));$configured=is_array($canonical)&&in_array(strtolower((string)($canonical['scheme']??'')),['http','https'],true)&&!empty($canonical['host'])?(string)($canonical['path']??''):null;
    if($configured!==null)$path=$configured;
    else{
        $doc=isset($_SERVER['DOCUMENT_ROOT'])?realpath((string)$_SERVER['DOCUMENT_ROOT']):false;$app=realpath(dirname(__DIR__));$path='';
        if($doc&&$app&&str_starts_with(str_replace('\\','/',$app),rtrim(str_replace('\\','/',$doc),'/').'/'))$path=substr(str_replace('\\','/',$app),strlen(rtrim(str_replace('\\','/',$doc),'/')));
        if($path==='')$path=str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/index.php')));
    }
    $path='/'.trim($path,'/');return $path==='/'?'/':$path.'/';
}

// Per-request CSP nonce for inline scripts. Generated once; the same value is
// referenced by the Content-Security-Policy header below and by nonce="..."
// attributes on inline <script> tags (added in index.php rendering).
function mininote_csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        try { $nonce = base64_encode(random_bytes(16)); }
        catch (Throwable $e) { $nonce = substr(hash('sha256', uniqid('', true)), 0, 24); }
    }
    return $nonce;
}

require_once __DIR__.'/network.php';
$requestIsHttps = mininote_request_is_https($config);
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
// Dynamic HTML embeds a session-specific CSRF token. File endpoints replace
// this default explicitly when a resource is verified as anonymously public.
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(self), geolocation=()');
header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; script-src 'self' 'nonce-".mininote_csp_nonce()."'; style-src 'self' 'unsafe-inline'; font-src 'self' data:; img-src 'self' data: blob: https:; media-src 'self' blob: https:; connect-src 'self'; frame-src http: https:; worker-src 'self'");
if ($requestIsHttps) header('Strict-Transport-Security: max-age=15552000; includeSubDomains');
date_default_timezone_set($config['timezone'] ?? 'UTC');

if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    session_name($config['session_name'] ?? 'mininote_session');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $requestIsHttps,
        'path' => mininote_session_cookie_path($config),
    ]);
    session_start();
}

require_once __DIR__ . '/preflight.php';
preflight_or_exit($config);
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/runtime.php';
mininote_runtime_enter($config);
prepare_storage_or_exit($config);
require_once __DIR__ . '/logging.php';
mininote_install_error_logging($config);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/text_import.php';
require_once __DIR__ . '/checklists.php';
require_once __DIR__ . '/bookmarks.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/public.php';
require_once __DIR__ . '/professional.php';
require_once __DIR__ . '/restore.php';
require_once __DIR__ . '/modules.php';
require_once __DIR__ . '/advanced.php';
require_once __DIR__.'/favorites.php';
require_once __DIR__.'/favorite_metadata.php';
require_once __DIR__.'/favorite_views.php';
require_once __DIR__.'/library_views.php';
require_once __DIR__.'/workspace.php';
require_once __DIR__.'/workspace_actions.php';
require_once __DIR__.'/library_transfer.php';
require_once __DIR__.'/maintenance.php';
require_once __DIR__.'/release_signatures.php';

require_once __DIR__.'/work_publish.php';
require_once __DIR__.'/note_html.php';
require_once __DIR__.'/studio_editor.php';

$db = db($config['db_path']);

// v1.4.2: migrations run only when the application schema version changes.
// Older releases rebuilt/backfilled schema data on every request, which made
// simple toggles and page loads unnecessarily expensive on SQLite/shared hosts.
$db->exec('CREATE TABLE IF NOT EXISTS app_meta (meta_key TEXT PRIMARY KEY, meta_value TEXT NOT NULL)');
$schemaTarget = 193;
$schemaStmt = $db->prepare('SELECT meta_value FROM app_meta WHERE meta_key=? LIMIT 1');
$schemaStmt->execute(['schema_version']);
$schemaCurrent = (int)($schemaStmt->fetchColumn() ?: 0);
$upgradeState=null;$upgradeMode=null;
if(is_file(mininote_upgrade_state_path($config))){
    try{
        $upgradeMode=mininote_runtime_exclusive($config);
        $upgradeState=json_decode((string)file_get_contents(mininote_upgrade_state_path($config)),true,32,JSON_THROW_ON_ERROR);
        if(!is_array($upgradeState)||empty($upgradeState['rollback']))throw new RuntimeException('وضعیت بروزرسانی نامعتبر است.');
        if(($upgradeState['phase']??null)!=='health'||($upgradeState['schema']??null)!==$schemaTarget||($upgradeState['version']??null)!==advanced_current_version()){
            if($schemaCurrent!==(int)($upgradeState['from_schema']??-1))throw new RuntimeException('بازگردانی مستقیم کد با اسکیما سازگار نیست.');
            mininote_upgrade_rollback($config,$upgradeState);http_response_code(503);exit('بروزرسانی ناتمام بازگردانده شد؛ صفحه را تازه‌سازی کنید.');
        }
    }catch(Throwable $e){mininote_log_event($config,'error','Update recovery pending',['detail'=>$e->getMessage()]);http_response_code(503);exit('تکمیل بروزرسانی در انتظار بررسی است.');}
}
if ($schemaCurrent < $schemaTarget) {
    $db->beginTransaction();
    try {
        initialize_schema($db);
        favorites_initialize_schema($db);
        professional_initialize_schema($db);
        modules_initialize_schema($db);
        advanced_initialize_schema($db);
        work_publish_schema($db);
        note_html_schema($db);
        seed_link_types($db);
        backfill_normalized_links($db);
        $saveSchema = $db->prepare('INSERT INTO app_meta(meta_key,meta_value) VALUES(?,?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value');
        $saveSchema->execute(['schema_version', (string)$schemaTarget]);
        if($upgradeState&&$db->query('PRAGMA foreign_key_check')->fetch())throw new RuntimeException('بررسی سلامت روابط پس از مهاجرت ناموفق بود.');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if($upgradeState&&$schemaCurrent===(int)$upgradeState['from_schema']){
            try{mininote_upgrade_rollback($config,$upgradeState);}catch(Throwable $rollbackError){mininote_log_event($config,'error','Update rollback failed',['detail'=>$rollbackError->getMessage()]);}
            http_response_code(503);exit('مهاجرت انجام نشد؛ وضعیت بروزرسانی را بررسی و صفحه را تازه‌سازی کنید.');
        }
        throw $e;
    }
}

if($upgradeState){
    @unlink(mininote_upgrade_state_path($config));
    @unlink((string)$config['data_path'].'/upgrade.lock');
    mininote_runtime_release($upgradeMode);
}

// Load enabled trusted plugins only after schema/registry is ready.
advanced_load_plugins($db);

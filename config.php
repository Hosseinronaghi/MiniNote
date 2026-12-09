<?php
$appRoot = __DIR__;
$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
$runtimeHome = getenv('HOME') ?: '';

// Keep writable/private application data outside the web root by default.
// Override with MININOTE_DATA_PATH when a hosting layout needs a custom location.
$dataPath = getenv('MININOTE_DATA_PATH') ?: '';
if ($dataPath === '') {
    if ($documentRoot) {
        $dataPath = dirname($documentRoot) . '/mininote-data';
    } elseif ($runtimeHome !== '' && is_dir($runtimeHome)) {
        $dataPath = rtrim($runtimeHome, '/\\') . '/mininote-data';
    } else {
        // Example layout: /srv/example/public/workspace -> /srv/example/mininote-data
        $dataPath = dirname(dirname($appRoot)) . '/mininote-data';
    }
}
$dataPath = rtrim($dataPath, '/\\');

$envFlag = static function (string $name, bool $default = false): bool {
    $value = getenv($name);
    if ($value === false || trim((string)$value) === '') return $default;
    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
};

return [
    // Optional TMDB API Read Access Token; kept on server, never in HTML.
    'tmdb_read_token' => getenv('MININOTE_TMDB_READ_TOKEN') ?: '',
    'app_name' => 'دفتر من',
    'timezone' => 'Asia/Tehran',
    'data_path' => $dataPath,
    'db_path' => getenv('MININOTE_DB_PATH') ?: $dataPath . '/database/app.sqlite',
    'upload_path' => getenv('MININOTE_UPLOAD_PATH') ?: $dataPath . '/uploads/projects',
    'chunk_path' => getenv('MININOTE_CHUNK_PATH') ?: $dataPath . '/temp/chunks',
    'backup_path' => getenv('MININOTE_BACKUP_PATH') ?: $dataPath . '/backups',
    'log_path' => getenv('MININOTE_LOG_PATH') ?: $dataPath . '/logs',
    'public_file_path' => getenv('MININOTE_PUBLIC_FILE_PATH') ?: $dataPath . '/public-files',
    'plugin_path' => getenv('MININOTE_PLUGIN_PATH') ?: $dataPath . '/plugins',
    'legacy_storage_path' => $appRoot . '/storage',
    'legacy_public_file_path' => $appRoot . '/files-storage',
    'legacy_plugin_path' => $appRoot . '/plugins',
    // Set this to the canonical public URL when Host headers/path detection are unreliable.
    'base_url' => rtrim((string)(getenv('MININOTE_BASE_URL') ?: ''), '/'),
    // Enable only when requests always pass through a trusted reverse proxy.
    'trust_proxy_headers' => $envFlag('MININOTE_TRUST_PROXY_HEADERS', false),
    'trusted_proxies' => array_filter(array_map('trim',explode(',',(string)(getenv('MININOTE_TRUSTED_PROXIES')?:'')))),
    // One-time secret required while creating the first administrator.
    'setup_token' => (string)(getenv('MININOTE_SETUP_TOKEN') ?: ''),
    'max_project_zip_mb' => 100, // legacy alias
    'max_project_file_mb' => 100,
    'max_library_file_mb' => 100,
    'max_bookmarks_file_mb' => 16,
    'link_health_batch' => 10,
    'link_health_timeout' => 6,
    'session_name' => 'mininote_session',
];

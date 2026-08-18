<?php
$appRoot = __DIR__;
$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
$home = getenv('HOME') ?: '';

// Keep writable/private application data outside the web root by default.
// Override with MININOTE_DATA_PATH when a hosting layout needs a custom location.
$dataPath = getenv('MININOTE_DATA_PATH') ?: '';
if ($dataPath === '') {
    if ($documentRoot) {
        $dataPath = dirname($documentRoot) . '/mininote-data';
    } elseif ($home !== '' && is_dir($home)) {
        $dataPath = rtrim($home, '/\\') . '/mininote-data';
    } else {
        // Example layout: /srv/example/public/workspace -> /srv/example/mininote-data
        $dataPath = dirname(dirname($appRoot)) . '/mininote-data';
    }
}
$dataPath = rtrim($dataPath, '/\\');

return [
    'app_name' => 'دفتر من',
    'timezone' => 'Asia/Tehran',
    'data_path' => $dataPath,
    'db_path' => getenv('MININOTE_DB_PATH') ?: $dataPath . '/database/app.sqlite',
    'upload_path' => getenv('MININOTE_UPLOAD_PATH') ?: $dataPath . '/uploads/projects',
    'chunk_path' => getenv('MININOTE_CHUNK_PATH') ?: $dataPath . '/temp/chunks',
    'backup_path' => getenv('MININOTE_BACKUP_PATH') ?: $dataPath . '/backups',
    'log_path' => getenv('MININOTE_LOG_PATH') ?: $dataPath . '/logs',
    'legacy_storage_path' => $appRoot . '/storage',
    'max_project_zip_mb' => 100, // legacy alias
    'max_project_file_mb' => 100,
    'max_library_file_mb' => 100,
    'max_bookmarks_file_mb' => 16,
    'link_health_batch' => 10,
    'link_health_timeout' => 6,
    'session_name' => 'mininote_session',
];

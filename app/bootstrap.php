<?php
$config = require __DIR__ . '/../config.php';
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(self), geolocation=()');
header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') header('Strict-Transport-Security: max-age=15552000; includeSubDomains');
date_default_timezone_set($config['timezone'] ?? 'UTC');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name($config['session_name'] ?? 'mininote_session');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'path' => '/',
    ]);
    session_start();
}

require_once __DIR__ . '/preflight.php';
preflight_or_exit($config);
require_once __DIR__ . '/storage.php';
prepare_storage_or_exit($config);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/bookmarks.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/public.php';
require_once __DIR__ . '/professional.php';

$db = db($config['db_path']);
initialize_schema($db);
professional_initialize_schema($db);
seed_link_types($db);
backfill_normalized_links($db);

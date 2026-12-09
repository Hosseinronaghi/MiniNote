<?php
/** MiniNote v1.6.2 — private file error/runtime logger and admin log reader. */

function mininote_request_id(): string
{
    static $id = null;
    if ($id !== null) return $id;
    try { $id = bin2hex(random_bytes(8)); }
    catch (Throwable $e) { $id = substr(hash('sha256', uniqid('', true)), 0, 16); }
    return $id;
}

function mininote_log_file(array $config, ?string $date = null): string
{
    $date = $date ?: date('Y-m-d');
    return rtrim((string)$config['log_path'], '/\\') . DIRECTORY_SEPARATOR . 'mininote-' . $date . '.jsonl';
}

function mininote_privacy_secret(array $config): string
{
    static $cache = [];
    $key = (string)($config['data_path'] ?? '');
    if (isset($cache[$key])) return $cache[$key];

    $dir = rtrim($key, '/\\') . DIRECTORY_SEPARATOR . 'secrets';
    $file = $dir . DIRECTORY_SEPARATOR . 'security.key';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_link($file)) return $cache[$key] = '';

    try { $value = bin2hex(random_bytes(32)); }
    catch (Throwable $e) { return $cache[$key] = ''; }

    $fh = @fopen($file, 'c+');
    if (!is_resource($fh)) return $cache[$key] = '';
    if (is_link($file) || !@flock($fh, LOCK_EX)) {
        fclose($fh);
        return $cache[$key] = '';
    }

    rewind($fh);
    $existing = trim((string)stream_get_contents($fh));
    if (strlen($existing) >= 32) {
        $value = $existing;
    } elseif (!ftruncate($fh, 0) || !rewind($fh) || fwrite($fh, $value) !== strlen($value) || !fflush($fh)) {
        $value = '';
    }
    @flock($fh, LOCK_UN);
    fclose($fh);

    if ($value !== '') {
        @chmod($file, 0600);
        return $cache[$key] = $value;
    }
    return $cache[$key] = '';
}

function mininote_private_hash(array $config,string $value): string
{
    $secret=mininote_privacy_secret($config);
    return $secret!==''?hash_hmac('sha256',$value,$secret):hash('sha256',$value);
}

function mininote_safe_log_uri(string $uri): string
{
    $uri=preg_replace('~/(share|file)/[^/?#]+~i','/$1/[redacted]',$uri)??$uri;
    $parts=parse_url($uri);if(!is_array($parts))return substr($uri,0,1000);
    $path=(string)($parts['path']??'');$query=[];
    parse_str((string)($parts['query']??''),$query);
    $sensitive=['token','share','sig','csrf','_csrf','password','share_password','key','secret'];
    array_walk_recursive($query,static function(&$value,$key)use($sensitive){if(in_array(strtolower((string)$key),$sensitive,true))$value='[redacted]';});
    $safeQuery=$query?http_build_query($query):'';
    return substr($path.($safeQuery!==''?'?'.$safeQuery:''),0,1000);
}

function mininote_log_event(array $config, string $level, string $message, array $context = []): void
{
    try {
        $dir = (string)$config['log_path'];
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (!is_dir($dir) || !is_writable($dir)) return;
        $user = $_SESSION['user'] ?? [];
        $row = [
            'time' => date(DATE_ATOM),
            'level' => strtoupper($level),
            'request_id' => mininote_request_id(),
            'message' => $message,
            'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
            'uri' => mininote_safe_log_uri((string)($_SERVER['REQUEST_URI'] ?? '')),
            'user_id' => (int)($user['id'] ?? 0),
            'ip_hash' => mininote_private_hash($config,(function_exists('mininote_client_ip')?mininote_client_ip($config):(string)($_SERVER['REMOTE_ADDR']??'unknown'))),
            'context' => $context,
        ];
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) return;
        @file_put_contents(mininote_log_file($config), $json . PHP_EOL, FILE_APPEND | LOCK_EX);
        @chmod(mininote_log_file($config), 0600);
    } catch (Throwable $ignored) {}
}

function mininote_install_error_logging(array $config): void
{
    // Do not expose detailed PHP errors to visitors; keep them in private logs.
    @ini_set('log_errors', '1');
    @ini_set('display_errors', '0');

    set_error_handler(function (int $severity, string $message, string $file, int $line) use ($config): bool {
        if (!(error_reporting() & $severity)) return false;
        $names = [E_ERROR=>'E_ERROR',E_WARNING=>'E_WARNING',E_PARSE=>'E_PARSE',E_NOTICE=>'E_NOTICE',E_CORE_ERROR=>'E_CORE_ERROR',E_CORE_WARNING=>'E_CORE_WARNING',E_COMPILE_ERROR=>'E_COMPILE_ERROR',E_COMPILE_WARNING=>'E_COMPILE_WARNING',E_USER_ERROR=>'E_USER_ERROR',E_USER_WARNING=>'E_USER_WARNING',E_USER_NOTICE=>'E_USER_NOTICE',E_RECOVERABLE_ERROR=>'E_RECOVERABLE_ERROR',E_DEPRECATED=>'E_DEPRECATED',E_USER_DEPRECATED=>'E_USER_DEPRECATED'];
        mininote_log_event($config, $severity === E_NOTICE || $severity === E_USER_NOTICE || $severity === E_DEPRECATED || $severity === E_USER_DEPRECATED ? 'notice' : 'warning', $message, [
            'php_severity' => $names[$severity] ?? (string)$severity,
            'file' => $file,
            'line' => $line,
        ]);
        return false; // Preserve normal PHP handling in addition to our private log.
    });

    set_exception_handler(function (Throwable $e) use ($config): void {
        if(isset($GLOBALS['mininote_page_buffer_level']))while(ob_get_level()>(int)$GLOBALS['mininote_page_buffer_level'])ob_end_clean();
        mininote_log_event($config, 'error', $e->getMessage(), [
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }
        $rid = htmlspecialchars(mininote_request_id(), ENT_QUOTES, 'UTF-8');
        echo '<!doctype html><meta charset="utf-8"><title>MiniNote - خطا</title><div style="font-family:system-ui;max-width:720px;margin:12vh auto;padding:24px;direction:rtl"><h1>خطای داخلی برنامه</h1><p>جزئیات خطا در گزارش خصوصی MiniNote ثبت شد.</p><p><small>Request ID: <code>'.$rid.'</code></small></p></div>';
    });

    register_shutdown_function(function () use ($config): void {
        $e = error_get_last();
        if (!$e || !in_array((int)$e['type'], [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR,E_RECOVERABLE_ERROR], true)) return;
        mininote_log_event($config, 'fatal', (string)$e['message'], [
            'php_severity' => (int)$e['type'],
            'file' => (string)$e['file'],
            'line' => (int)$e['line'],
        ]);
    });
}

function mininote_log_files(array $config): array
{
    $dir = (string)$config['log_path'];
    if (!is_dir($dir)) return [];
    $rows = [];
    foreach (glob($dir . DIRECTORY_SEPARATOR . 'mininote-*.jsonl') ?: [] as $path) {
        if (!is_file($path)) continue;
        $rows[] = ['name'=>basename($path),'path'=>$path,'mtime'=>(int)@filemtime($path),'size'=>(int)@filesize($path)];
    }
    usort($rows, fn($a,$b) => $b['mtime'] <=> $a['mtime']);
    return $rows;
}

function mininote_recent_error_logs(array $config, int $limit = 250): array
{
    $out = [];
    foreach (array_slice(mininote_log_files($config), 0, 14) as $file) {
        $fh = @fopen($file['path'], 'rb');
        if (!$fh) continue;
        while (($line = fgets($fh)) !== false) {
            $row = json_decode(trim($line), true);
            if (is_array($row)) $out[] = $row;
        }
        fclose($fh);
    }
    usort($out, fn($a,$b) => strcmp((string)($b['time']??''), (string)($a['time']??'')));
    return array_slice($out, 0, max(1, min(1000, $limit)));
}

function mininote_clear_error_logs(array $config): int
{
    $n = 0;
    foreach (mininote_log_files($config) as $f) if (@unlink($f['path'])) $n++;
    return $n;
}

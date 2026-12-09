<?php
function user_count(PDO $db): int
{
    static $cache=[];$oid=spl_object_id($db);
    if(array_key_exists($oid,$cache))return $cache[$oid];
    return $cache[$oid]=(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function valid_username(string $username): bool
{
    return (bool)preg_match('/\A[\p{L}\p{N}_.@-]{3,64}\z/u',$username);
}

function normalize_display_name(string $name): string
{
    $name=trim(preg_replace('/\s+/u',' ',$name)??$name);
    return text_substr($name,0,120);
}

function require_auth(): array
{
    $user = current_user();
    if (!$user) redirect('login.php');
    // Refresh the account state on every authenticated request so an account
    // disabled by another administrator loses access immediately.
    global $db;
    if ($db instanceof PDO && !empty($user['id'])) {
        $stmt = $db->prepare('SELECT id,username,display_name,role,is_active,session_version FROM users WHERE id=? LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $fresh = $stmt->fetch();
        if (!$fresh || empty($fresh['is_active']) || (int)($user['session_version']??0)!==(int)($fresh['session_version']??1)) {
            logout_user();
            redirect('login.php');
        }
        $_SESSION['user'] = [
            'id'=>(int)$fresh['id'],
            'username'=>(string)$fresh['username'],
            'display_name'=>(string)$fresh['display_name'],
            'role'=>(string)($fresh['role'] ?? 'user'),
            'session_version'=>(int)($fresh['session_version'] ?? 1),
        ];
        $user = $_SESSION['user'];
    }
    return $user;
}

function login_user(PDO $db, string $username, string $password): bool
{
    $stmt = $db->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    if (!$user || empty($user['is_active']) || !password_verify($password, $user['password_hash'])) return false;

    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'display_name' => $user['display_name'],
        'role' => $user['role'] ?? 'user',
        'session_version' => (int)($user['session_version'] ?? 1),
    ];
    $db->prepare('UPDATE users SET last_login_at=? WHERE id=?')->execute([now(), $user['id']]);
    return true;
}

function security_attempt_hash(array $config,string $value): string
{
    return mininote_private_hash($config,$value);
}

function security_attempt_limited(PDO $db,array $config,string $action,string $subject,int $subjectLimit=8,int $ipLimit=30,int $windowSeconds=900): bool
{
    $cutoff=date('Y-m-d H:i:s',time()-max(60,$windowSeconds));
    $ip=security_attempt_hash($config,mininote_client_ip($config));
    $subjectHash=security_attempt_hash($config,$action.'|'.text_lower(trim($subject)));
    $q=$db->prepare('SELECT COUNT(*) FROM security_attempts WHERE action=? AND succeeded=0 AND subject_hash=? AND created_at>=?');$q->execute([$action,$subjectHash,$cutoff]);
    if((int)$q->fetchColumn()>=$subjectLimit)return true;
    $q=$db->prepare('SELECT COUNT(*) FROM security_attempts WHERE action=? AND succeeded=0 AND ip_hash=? AND created_at>=?');$q->execute([$action,$ip,$cutoff]);
    return (int)$q->fetchColumn()>=$ipLimit;
}

function security_record_attempt(PDO $db,array $config,string $action,string $subject,bool $succeeded): void
{
    $ip=security_attempt_hash($config,mininote_client_ip($config));
    $subjectHash=security_attempt_hash($config,$action.'|'.text_lower(trim($subject)));
    if($succeeded)$db->prepare('DELETE FROM security_attempts WHERE action=? AND subject_hash=? AND succeeded=0')->execute([$action,$subjectHash]);
    $db->prepare('INSERT INTO security_attempts(action,subject_hash,ip_hash,succeeded,created_at) VALUES(?,?,?,?,?)')->execute([$action,$subjectHash,$ip,$succeeded?1:0,now()]);
    if(random_int(1,50)===1)$db->prepare('DELETE FROM security_attempts WHERE created_at<?')->execute([date('Y-m-d H:i:s',time()-604800)]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
}


function user_is_admin(PDO $db, ?int $userId = null): bool
{
    $sessionUser=current_user();
    $userId=$userId ?: (int)($sessionUser['id']??0);
    if($userId<1)return false;
    // require_auth() already refreshes role/is_active once per authenticated request.
    // Reuse that fresh session state instead of querying users repeatedly in menu,
    // module checks and page rendering.
    if($sessionUser && (int)($sessionUser['id']??0)===$userId){
        return (($sessionUser['role']??'user')==='admin');
    }
    static $cache=[];$key=spl_object_id($db).':'.$userId;
    if(array_key_exists($key,$cache))return $cache[$key];
    $stmt=$db->prepare("SELECT role,is_active FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$userId]);$row=$stmt->fetch();
    return $cache[$key]=(bool)($row&&!empty($row['is_active'])&&(($row['role']??'user')==='admin'));
}

function require_admin(PDO $db): array
{
    $user = require_auth();
    if (!user_is_admin($db, (int)$user['id'])) {
        http_response_code(403);
        exit('دسترسی مدیریت کاربران مجاز نیست.');
    }
    return $user;
}

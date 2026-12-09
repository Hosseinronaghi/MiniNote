<?php

function default_link_types(): array
{
    return [
        'website' => ['سایت', '◎'],
        'ai' => ['هوش مصنوعی', '✦'],
        'music' => ['موسیقی', '♫'],
        'film' => ['فیلم و سریال', '▶'],
        'software' => ['نرم‌افزار', '⌘'],
        'webdev' => ['توسعه وب', '⌗'],
        'wordpress' => ['وردپرس', 'W'],
        'design' => ['طراحی و تصویر', '◈'],
        'tool' => ['ابزار آنلاین', '⚒'],
        'security' => ['امنیت', '◇'],
        'server' => ['سرور و شبکه', '▦'],
        'news' => ['خبر و رسانه', '◫'],
        'knowledge' => ['دانش و مرجع', '▤'],
        'wikipedia' => ['ویکی‌پدیا', 'W'],
        'education' => ['آموزش', '⌁'],
        'social' => ['شبکه اجتماعی', '◉'],
        'download' => ['دانلود و آپلود', '⇩'],
        'store' => ['فروشگاه', '▱'],
        'entertainment' => ['سرگرمی', '✧'],
        'personal' => ['شخصی', '●'],
        'docs' => ['مستندات', '▥'],
        'other' => ['سایر', '◆'],
    ];
}

function seed_link_types(PDO $db): void
{
    $exists = $db->prepare('SELECT 1 FROM link_type_definitions WHERE user_id=0 AND type_key=? LIMIT 1');
    $insert = $db->prepare('INSERT INTO link_type_definitions(user_id,type_key,label,icon,is_system,created_at) VALUES(?,?,?,?,1,?)');
    foreach (default_link_types() as $key => [$label,$icon]) {
        $exists->execute([$key]);
        if (!$exists->fetchColumn()) $insert->execute([0,$key,$label,$icon,now()]);
    }
}

function link_types(?PDO $db = null, int $uid = 0): array
{
    $fallback = default_link_types();
    if (!$db) return $fallback;
    try {
        $stmt = $db->prepare('SELECT type_key,label,icon FROM link_type_definitions WHERE user_id IN (0,?) ORDER BY is_system ASC,id');
        $stmt->execute([$uid]);
        $rows = $stmt->fetchAll();
        if (!$rows) return $fallback;
        $types = [];
        foreach ($rows as $row) $types[(string)$row['type_key']] = [(string)$row['label'], (string)$row['icon']];
        return $types + $fallback;
    } catch (Throwable $e) {
        return $fallback;
    }
}

function slug_key(string $value): string
{
    $value = trim($value);
    if ($value === '') return 'custom';
    $ascii = strtolower(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $value) ?? '');
    $ascii = trim($ascii, '-_');
    if ($ascii !== '') return text_substr($ascii, 0, 40);
    return 'custom-' . substr(hash('sha256', $value), 0, 10);
}

function tracking_parameter_names(): array
{
    return ['gclid','dclid','fbclid','msclkid','yclid','gad_source','gad_campaignid','gbraid','wbraid','mc_cid','mc_eid'];
}

function is_tracking_parameter(string $key): bool
{
    $key = strtolower(rawurldecode($key));
    if (str_starts_with($key, 'utm_') || str_starts_with($key, 'hsa_')) return true;
    return in_array($key, tracking_parameter_names(), true);
}

function strip_tracking_parameters(string $url): string
{
    $url = normalize_http_url($url);
    if ($url === '') return '';
    $parts = parse_url($url);
    if (!$parts) return $url;
    $pairs = [];
    if (!empty($parts['query'])) {
        foreach (explode('&', (string)$parts['query']) as $pair) {
            if ($pair === '') continue;
            $key = explode('=', $pair, 2)[0] ?? '';
            if (!is_tracking_parameter($key)) $pairs[] = $pair;
        }
    }
    $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
    $host = strtolower((string)($parts['host'] ?? ''));
    $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
    $user = $parts['user'] ?? '';
    $pass = isset($parts['pass']) ? ':' . $parts['pass'] : '';
    $auth = $user !== '' ? $user . $pass . '@' : '';
    $path = (string)($parts['path'] ?? '');
    if ($path === '') $path = '/';
    $query = $pairs ? '?' . implode('&', $pairs) : '';
    $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
    return $scheme . '://' . $auth . $host . $port . $path . $query . $fragment;
}

function normalized_link_url(string $url): string
{
    $clean = strip_tracking_parameters($url);
    if ($clean === '') return '';
    $parts = parse_url($clean);
    if (!$parts) return $clean;
    $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
    $host = strtolower((string)($parts['host'] ?? ''));
    if (str_starts_with($host, 'www.')) $host = substr($host, 4);
    $port = (int)($parts['port'] ?? 0);
    $portPart = ($port && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) ? ':' . $port : '';
    $path = (string)($parts['path'] ?? '/');
    if ($path === '') $path = '/';
    if ($path !== '/') $path = rtrim($path, '/');
    $pairs = [];
    if (!empty($parts['query'])) {
        foreach (explode('&', (string)$parts['query']) as $pair) if ($pair !== '') $pairs[] = $pair;
        sort($pairs, SORT_STRING);
    }
    $query = $pairs ? '?' . implode('&', $pairs) : '';
    $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#' . $parts['fragment'] : '';
    return $scheme . '://' . $host . $portPart . $path . $query . $fragment;
}

function text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function contains_any(string $haystack, array $needles): bool
{
    foreach ($needles as $needle) if ($needle !== '' && str_contains($haystack, text_lower($needle))) return true;
    return false;
}

function auto_classify_link(string $title, string $url, string $folder = ''): array
{
    $host = text_lower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
    $text = text_lower($title . ' ' . $url . ' ' . $folder);
    $type = 'website';

    $rules = [
        'wikipedia' => ['wikipedia.org','wikimedia.org','wmcloud.org','toolforge.org','wikidata.org','ویکی‌پدیا','ویکی پدیا','wikimedia','wikipedia'],
        'ai' => ['chatgpt','openai','claude','anthropic','groq.com','together.ai','fireworks.ai','huggingface','mistral','gemini','aistudio.google','mimo','promptperfect','perplexity','هوش مصنوعی','artificial intelligence',' ai '],
        'wordpress' => ['wordpress','woocommerce','wp-admin','wp-login','elementor','metabox.io','themeforest','codecanyon','وردپرس','ووکامرس'],
        'music' => ['spotify','soundcloud','music','concert','radio','last.fm','bandcamp','موسیقی','آهنگ','کنسرت','پادکست','podcast'],
        'film' => ['imdb','rottentomatoes','letterboxd','movie','movies','cinema','film','netflix','فیلم','سینما','سریال'],
        'security' => ['virustotal','shodan','kaspersky','veracrypt','whois','security','infosec','encrypt','pgp','امنیت','رمزنگاری'],
        'server' => ['ubuntu','debian','centos','linux','server','hosting','nginx','apache','docker','cloudflare','aws.amazon','digitalocean','سرور','هاست','شبکه'],
        'webdev' => ['github','gitlab','codepen','jsfiddle','w3schools','developer.mozilla','mdn','php.net','composer','npmjs','jupyter','colab','html','css','javascript','برنامه نویسی','برنامه‌نویسی'],
        'design' => ['canva','adobe','freepik','flickr','unsplash','fontawesome','dribbble','behance','design','photo','graphic','تصویر','گرافیک','فونت','عکاسی'],
        'social' => ['facebook','instagram','twitter','x.com','telegram','whatsapp','reddit','linkedin','tiktok','شبکه اجتماعی','اینستاگرام','تلگرام'],
        'download' => ['wetransfer','mediafire','4shared','sendspace','gofile','dropbox','upload','download','filehippo','filehorse','آپلود','دانلود'],
        'software' => ['software','softpedia','filehippo','filehorse','rufus','browser','windows','نرم افزار','نرم‌افزار'],
        'news' => ['bbc.','reuters','nytimes','news','خبر','رسانه'],
        'education' => ['coursera','udemy','ted.com','academy','tutorial','learn','آموزش','دانشگاه'],
        'store' => ['amazon.','ebay.','shop','store','فروشگاه','خرید'],
        'docs' => ['docs.','documentation','developer.','support.','راهنما','مستندات'],
        'knowledge' => ['encyclopedia','reference','dictionary','research','science','مرجع','دانشنامه','پژوهش'],
        'entertainment' => ['game','gaming','fun','entertainment','بازی','سرگرمی'],
    ];
    foreach ($rules as $candidate => $needles) {
        if (contains_any($text, $needles)) { $type = $candidate; break; }
    }

    $tags = [];
    $leaf = trim((string)preg_replace('~^.*\s/\s~u', '', $folder));
    if ($leaf !== '' && text_len($leaf) <= 40 && !in_array(text_lower($leaf), ['toolbar','menu','bookmarks toolbar','bookmarks menu'], true)) $tags[] = $leaf;
    if ($host !== '') {
        $hostTag = preg_replace('/^www\./i', '', $host) ?? $host;
        if ($hostTag !== '') $tags[] = $hostTag;
    }
    $typeLabels = default_link_types();
    if (isset($typeLabels[$type])) $tags[] = $typeLabels[$type][0];
    $tags = array_values(array_unique(array_filter(array_map('trim', $tags))));
    return [$type, array_slice($tags, 0, 6)];
}

function firefox_timestamp_to_sql($value): ?string
{
    if (!is_numeric($value) || (float)$value <= 0) return null;
    $raw = (float)$value;
    $seconds = $raw > 100000000000000 ? $raw / 1000000 : ($raw > 100000000000 ? $raw / 1000 : $raw);
    if ($seconds < 946684800 || $seconds > 4102444800) return null;
    return date('Y-m-d H:i:s', (int)$seconds);
}

function parse_firefox_json_bookmarks(string $json): array
{
    $root = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($root)) throw new RuntimeException('ساختار JSON فایرفاکس معتبر نیست.');
    $items = [];
    $walk = function(array $node, array $path) use (&$walk, &$items): void {
        $isContainer = ((int)($node['typeCode'] ?? 0) === 2) || (($node['type'] ?? '') === 'text/x-moz-place-container');
        $title = trim((string)($node['title'] ?? ''));
        $nextPath = $path;
        if ($isContainer && $title !== '') $nextPath[] = $title;
        $uri = trim((string)($node['uri'] ?? ''));
        if ($uri !== '' && normalize_http_url($uri) !== '') {
            $items[] = [
                'title' => $title !== '' ? $title : ((string)(parse_url($uri, PHP_URL_HOST) ?: $uri)),
                'url' => $uri,
                'folder' => implode(' / ', $path),
                'source_guid' => (string)($node['guid'] ?? ''),
                'source_added_at' => firefox_timestamp_to_sql($node['dateAdded'] ?? null),
                'source_modified_at' => firefox_timestamp_to_sql($node['lastModified'] ?? null),
            ];
        }
        foreach (($node['children'] ?? []) as $child) if (is_array($child)) $walk($child, $nextPath);
    };
    $walk($root, []);
    return $items;
}

function parse_netscape_html_bookmarks(string $html): array
{
    $items = [];
    $stack = [];
    $pendingFolder = null;
    $normalized = preg_replace('~(<\/?DL\b[^>]*>|<DT\b[^>]*>|<H3\b[^>]*>.*?</H3>|<A\b[^>]*>.*?</A>)~is', "\n$1\n", $html) ?? $html;
    foreach (preg_split('/\R/u', $normalized) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('~<H3\b[^>]*>(.*?)</H3>~is', $line, $m)) {
            $pendingFolder = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            continue;
        }
        if (preg_match('~<DL\b~i', $line)) {
            if ($pendingFolder !== null) { $stack[] = $pendingFolder; $pendingFolder = null; }
            continue;
        }
        if (preg_match('~</DL>~i', $line)) {
            if ($stack) array_pop($stack);
            continue;
        }
        if (preg_match('~<A\b([^>]*)>(.*?)</A>~is', $line, $m)) {
            if (!preg_match('~HREF\s*=\s*(["\'])(.*?)\1~is', $m[1], $hm)) continue;
            $uri = html_entity_decode($hm[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (normalize_http_url($uri) === '') continue;
            $title = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $items[] = [
                'title' => $title !== '' ? $title : ((string)(parse_url($uri, PHP_URL_HOST) ?: $uri)),
                'url' => $uri,
                'folder' => implode(' / ', $stack),
                'source_guid' => '',
                'source_added_at' => null,
                'source_modified_at' => null,
            ];
        }
    }
    return $items;
}

function parse_mininote_links_json(string $json): array
{
    $root = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($root) || ($root['format'] ?? '') !== 'mininote-links' || !is_array($root['links'] ?? null)) {
        throw new RuntimeException('ساختار JSON اختصاصی MiniNote معتبر نیست.');
    }
    $items = [];
    foreach ($root['links'] as $row) {
        if (!is_array($row)) continue;
        $uri = trim((string)($row['url'] ?? ''));
        if ($uri === '' || normalize_http_url($uri) === '') continue;
        $items[] = [
            'title' => trim((string)($row['title'] ?? '')),
            'url' => $uri,
            'folder' => trim((string)($row['folder'] ?? '')),
            'source_folder' => trim((string)($row['source_folder'] ?? ($row['folder'] ?? ''))),
            'source_guid' => (string)($row['source_guid'] ?? ''),
            'source_added_at' => $row['source_added_at'] ?? null,
            'source_modified_at' => $row['source_modified_at'] ?? null,
            'link_type' => trim((string)($row['link_type'] ?? '')),
            'tags' => is_array($row['tags'] ?? null) ? $row['tags'] : [],
            'description' => trim((string)($row['description'] ?? '')),
        ];
    }
    return $items;
}

function parse_bookmark_file(string $contents, string $name = ''): array
{
    $trim = ltrim($contents);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'json' || str_starts_with($trim, '{') || str_starts_with($trim, '[')) {
        $decoded = json_decode($contents, true, 512, JSON_BIGINT_AS_STRING);
        if (is_array($decoded) && ($decoded['format'] ?? '') === 'mininote-links') {
            return ['source'=>'mininote-json','items'=>parse_mininote_links_json($contents)];
        }
        return ['source'=>'firefox-json','items'=>parse_firefox_json_bookmarks($contents)];
    }
    return ['source'=>'bookmark-html','items'=>parse_netscape_html_bookmarks($contents)];
}

function save_link_tags(PDO $db, int $uid, int $linkId, array|string $tags): void
{
    if (is_string($tags)) $tags = preg_split('/[,،\n]+/u', $tags) ?: [];
    $clean = [];
    foreach ($tags as $tag) {
        $tag = trim((string)$tag);
        if ($tag === '' || text_len($tag) > 50) continue;
        $clean[text_lower($tag)] = $tag;
        if (count($clean) >= 12) break;
    }
    $db->prepare('DELETE FROM link_tag_map WHERE link_id=?')->execute([$linkId]);
    if (!$clean) return;
    $find = $db->prepare('SELECT id FROM link_tags WHERE user_id=? AND name=? COLLATE NOCASE LIMIT 1');
    $insTag = $db->prepare('INSERT INTO link_tags(user_id,name,created_at) VALUES(?,?,?)');
    $map = $db->prepare('INSERT OR IGNORE INTO link_tag_map(link_id,tag_id) VALUES(?,?)');
    foreach ($clean as $tag) {
        $find->execute([$uid,$tag]);
        $tagId = (int)$find->fetchColumn();
        if (!$tagId) { $insTag->execute([$uid,$tag,now()]); $tagId = (int)$db->lastInsertId(); }
        $map->execute([$linkId,$tagId]);
    }
}

function get_link_tags(PDO $db, int $linkId): array
{
    $s = $db->prepare('SELECT t.name FROM link_tags t JOIN link_tag_map m ON m.tag_id=t.id WHERE m.link_id=? ORDER BY t.name COLLATE NOCASE');
    $s->execute([$linkId]);
    return array_map(fn($r)=>(string)$r['name'], $s->fetchAll());
}

function import_bookmark_items(PDO $db, int $uid, array $items, string $source, array $options = []): array
{
    $preserveFolders = !empty($options['preserve_folders']);
    $prefix = trim((string)($options['folder_prefix'] ?? ''));
    $cleanTracking = !array_key_exists('clean_tracking', $options) || !empty($options['clean_tracking']);
    $autoClassify = !array_key_exists('auto_classify', $options) || !empty($options['auto_classify']);
    $analysisOnly = !empty($options['analysis_only']);
    $report = ['total'=>count($items),'new'=>0,'duplicates'=>0,'invalid'=>0,'tracking_cleaned'=>0,'types'=>[],'folders'=>[],'source'=>$source];
    $existingNorms = [];
    $uq = $db->prepare('SELECT normalized_url FROM links WHERE user_id=?');
    $uq->execute([$uid]);
    foreach ($uq->fetchAll(PDO::FETCH_COLUMN) as $u) $existingNorms[(string)$u] = true;
    $seen = [];
    $insert = $db->prepare('INSERT INTO links(user_id,title,url,normalized_url,link_type,folder,description,is_favorite,source,source_folder,source_guid,source_added_at,source_modified_at,imported_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    if (!$analysisOnly) $db->beginTransaction();
    try {
        foreach (array_slice($items, 0, 10000) as $item) {
            $raw = normalize_http_url((string)($item['url'] ?? ''));
            if ($raw === '') { $report['invalid']++; continue; }
            $clean = $cleanTracking ? strip_tracking_parameters($raw) : $raw;
            if ($clean !== $raw) $report['tracking_cleaned']++;
            $norm = normalized_link_url($clean);
            if ($norm === '') { $report['invalid']++; continue; }
            if (isset($seen[$norm]) || isset($existingNorms[$norm])) { $report['duplicates']++; $seen[$norm]=true; continue; }
            $seen[$norm]=true;
            $title = trim((string)($item['title'] ?? '')) ?: ((string)(parse_url($clean, PHP_URL_HOST) ?: $clean));
            $organizedFolder = trim((string)($item['folder'] ?? ''));
            $sourceFolder = trim((string)($item['source_folder'] ?? $organizedFolder));
            $folder = $preserveFolders ? $organizedFolder : '';
            if ($prefix !== '') $folder = trim($prefix . ($folder !== '' ? ' / ' . $folder : ''), ' /');

            [$autoType,$autoTags] = $autoClassify ? auto_classify_link($title,$clean,$sourceFolder) : ['website',[]];
            $requestedType = trim((string)($item['link_type'] ?? ''));
            $validTypes = link_types($db,$uid);
            $type = ($requestedType !== '' && array_key_exists($requestedType,$validTypes)) ? $requestedType : $autoType;
            $providedTags = is_array($item['tags'] ?? null) ? $item['tags'] : [];
            $tags = array_values(array_unique(array_merge($providedTags,$autoTags)));
            $description = trim((string)($item['description'] ?? ''));

            $report['types'][$type] = ($report['types'][$type] ?? 0) + 1;
            if ($organizedFolder !== '') $report['folders'][$organizedFolder] = ($report['folders'][$organizedFolder] ?? 0) + 1;
            $report['new']++;
            if ($analysisOnly) continue;
            $created = (string)($item['source_added_at'] ?? '') ?: now();
            $updated = (string)($item['source_modified_at'] ?? '') ?: $created;
            $insert->execute([$uid,$title,$clean,$norm,$type,$folder,$description,0,$source,$sourceFolder,(string)($item['source_guid']??''),$item['source_added_at']??null,$item['source_modified_at']??null,now(),$created,$updated]);
            $linkId = (int)$db->lastInsertId();
            save_link_tags($db,$uid,$linkId,$tags);
        }
        if (!$analysisOnly) $db->commit();
    } catch (Throwable $e) {
        if (!$analysisOnly && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    arsort($report['types']);
    arsort($report['folders']);
    return $report;
}

function link_health_meta(string $status): array
{
    return match ($status) {
        'active' => ['فعال','●'],
        'redirected' => ['انتقال‌یافته','↪'],
        'restricted' => ['نیازمند ورود/محدود','◐'],
        'limited' => ['محدودیت درخواست','◔'],
        'warning' => ['مشکل موقت','△'],
        'broken' => ['احتمالاً غیرفعال','!'],
        'dead' => ['غیرفعال','×'],
        'blocked' => ['بررسی‌نشده امنیتی','◇'],
        default => ['بررسی‌نشده','○'],
    };
}

function public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function resolve_public_host(string $host): array
{
    $host = trim($host, '[]');
    if ($host === '' || text_lower($host) === 'localhost' || str_ends_with(text_lower($host), '.local') || str_ends_with(text_lower($host), '.internal')) return [];
    if (filter_var($host, FILTER_VALIDATE_IP)) return public_ip($host) ? [$host] : [];
    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach ($records ?: [] as $r) {
            $ip = (string)($r['ip'] ?? ($r['ipv6'] ?? ''));
            if ($ip !== '') $ips[] = $ip;
        }
    }
    if (!$ips) foreach (@gethostbynamel($host) ?: [] as $ip) $ips[] = $ip;
    $ips = array_values(array_unique($ips));
    if (!$ips) return [];
    foreach ($ips as $ip) if (!public_ip($ip)) return [];
    return $ips;
}

function resolve_relative_url(string $base, string $location): string
{
    $location = trim($location);
    if ($location === '') return '';
    if (preg_match('~^https?://~i', $location)) return normalize_http_url($location);
    $b = parse_url($base);
    if (!$b || empty($b['host'])) return '';
    $scheme = $b['scheme'] ?? 'https';
    $host = $b['host'];
    $port = isset($b['port']) ? ':' . (int)$b['port'] : '';
    if (str_starts_with($location, '//')) return normalize_http_url($scheme . ':' . $location);
    if (str_starts_with($location, '/')) return normalize_http_url($scheme . '://' . $host . $port . $location);
    $path = (string)($b['path'] ?? '/');
    $dir = preg_replace('~/[^/]*$~', '/', $path) ?: '/';
    $full = $dir . $location;
    $segments = [];
    foreach (explode('/', $full) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') array_pop($segments); else $segments[] = $seg;
    }
    return normalize_http_url($scheme . '://' . $host . $port . '/' . implode('/', $segments));
}

function curl_head_once(string $url, string $ip, int $timeout = 6): array
{
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = (string)($parts['host'] ?? '');
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    if (!in_array($port, [80,443], true)) return ['code'=>0,'error'=>'پورت غیرمجاز برای بررسی','location'=>''];
    $headers = [];
    $resolveIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    $run = function(bool $head) use ($url,$resolveIp,$timeout,$host,$port,&$headers): array {
        $headers = [];
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(4,$timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'MiniNote-LinkChecker/1.2 (+personal bookmark health check)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $resolveIp],
            CURLOPT_HEADERFUNCTION => function($ch,$line) use (&$headers) {
                $len = strlen($line); $p = strpos($line, ':');
                if ($p !== false) $headers[strtolower(trim(substr($line,0,$p)))] = trim(substr($line,$p+1));
                return $len;
            },
        ];
        if ($head) $opts[CURLOPT_NOBODY] = true;
        else { $received=0;$opts[CURLOPT_HTTPGET] = true; $opts[CURLOPT_RANGE] = '0-0'; $opts[CURLOPT_WRITEFUNCTION] = function($ch,$data)use(&$received){$received+=strlen($data);return $received>65536?0:strlen($data);}; }
        curl_setopt_array($ch,$opts);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return ['code'=>$code,'error'=>$error,'location'=>(string)($headers['location']??'')];
    };
    $result = $run(true);
    if (in_array($result['code'], [400,405], true)) $result = $run(false);
    return $result;
}

function check_link_health(string $url, int $timeout = 6): array
{
    if (!function_exists('curl_init')) return ['status'=>'blocked','http_status'=>0,'final_url'=>'','error'=>'افزونه cURL روی PHP فعال نیست.'];
    $current = normalize_http_url($url);
    if ($current === '') return ['status'=>'broken','http_status'=>0,'final_url'=>'','error'=>'URL نامعتبر'];
    $original = $current;
    $lastCode = 0;
    for ($hop=0; $hop<5; $hop++) {
        $p = parse_url($current);
        $host = (string)($p['host'] ?? '');
        $scheme = strtolower((string)($p['scheme'] ?? ''));
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($scheme,['http','https'],true) || !in_array($port,[80,443],true)) return ['status'=>'blocked','http_status'=>0,'final_url'=>'','error'=>'نشانی یا پورت برای بررسی سروری مجاز نیست.'];
        $ips = resolve_public_host($host);
        if (!$ips) return ['status'=>'blocked','http_status'=>0,'final_url'=>'','error'=>'دامنه به IP عمومی قابل‌اعتماد resolve نشد.'];
        $res = curl_head_once($current,$ips[0],$timeout);
        $lastCode = (int)$res['code'];
        if ($lastCode >= 300 && $lastCode < 400 && $res['location'] !== '') {
            $next = resolve_relative_url($current,$res['location']);
            if ($next === '' || $next === $current) break;
            $current = $next;
            continue;
        }
        if ($lastCode >= 200 && $lastCode < 400) return ['status'=>$current!==$original?'redirected':'active','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>''];
        if (in_array($lastCode,[401,403],true)) return ['status'=>'restricted','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>''];
        if ($lastCode === 429) return ['status'=>'limited','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>''];
        if ($lastCode >= 500) return ['status'=>'warning','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>'خطای موقت سرور'];
        if (in_array($lastCode,[404,410],true)) return ['status'=>'broken','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>'صفحه پیدا نشد'];
        if ($lastCode > 0) return ['status'=>'broken','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>'پاسخ HTTP ناموفق'];
        return ['status'=>'broken','http_status'=>0,'final_url'=>'','error'=>$res['error'] ?: 'عدم پاسخ'];
    }
    return ['status'=>'broken','http_status'=>$lastCode,'final_url'=>$current!==$original?$current:'','error'=>'زنجیره Redirect بیش از حد یا نامعتبر'];
}

function apply_link_health_result(PDO $db, int $uid, int $linkId, array $result): string
{
    $stmt = $db->prepare('SELECT failure_count FROM links WHERE id=? AND user_id=?');
    $stmt->execute([$linkId,$uid]);
    $oldFailures = $stmt->fetchColumn();
    if ($oldFailures === false) return 'unknown';
    $status = (string)($result['status'] ?? 'broken');
    $isFailure = in_array($status,['broken','warning'],true);
    $failures = $isFailure ? ((int)$oldFailures + 1) : (in_array($status,['active','redirected'],true) ? 0 : (int)$oldFailures);
    if ($isFailure && $failures >= 3) $status = 'dead';
    $checked = now();
    $db->prepare('UPDATE links SET health_status=?,http_status=?,final_url=?,last_checked_at=?,failure_count=?,last_error=? WHERE id=? AND user_id=?')
       ->execute([$status,(int)($result['http_status']??0),(string)($result['final_url']??''),$checked,$failures,(string)($result['error']??''),$linkId,$uid]);
    $db->prepare('INSERT INTO link_health_checks(link_id,status,http_status,final_url,error,checked_at) VALUES(?,?,?,?,?,?)')
       ->execute([$linkId,$status,(int)($result['http_status']??0),(string)($result['final_url']??''),(string)($result['error']??''),$checked]);
    $db->prepare('DELETE FROM link_health_checks WHERE link_id=? AND id NOT IN (SELECT id FROM link_health_checks WHERE link_id=? ORDER BY id DESC LIMIT 12)')->execute([$linkId,$linkId]);
    return $status;
}

function backfill_normalized_links(PDO $db): void
{
    try {
        $rows = $db->query("SELECT id,url FROM links WHERE normalized_url IS NULL OR normalized_url='' LIMIT 10000")->fetchAll();
        $u = $db->prepare('UPDATE links SET normalized_url=? WHERE id=?');
        foreach ($rows as $row) $u->execute([normalized_link_url((string)$row['url']), (int)$row['id']]);
    } catch (Throwable $e) {}
}

function link_cleanup_stats(PDO $db, int $uid): array
{
    $stats = [];
    $queries = [
        'total' => 'SELECT COUNT(*) FROM links WHERE user_id=?',
        'duplicates' => "SELECT COALESCE(SUM(c-1),0) FROM (SELECT COUNT(*) c FROM links WHERE user_id=? AND normalized_url<>'' GROUP BY normalized_url HAVING COUNT(*)>1)",
        'http' => "SELECT COUNT(*) FROM links WHERE user_id=? AND url LIKE 'http://%'",
        'https' => "SELECT COUNT(*) FROM links WHERE user_id=? AND url LIKE 'https://%'",
        'unknown' => "SELECT COUNT(*) FROM links WHERE user_id=? AND health_status='unknown'",
        'problem' => "SELECT COUNT(*) FROM links WHERE user_id=? AND health_status IN ('broken','warning')",
        'dead' => "SELECT COUNT(*) FROM links WHERE user_id=? AND health_status='dead'",
        'redirected' => "SELECT COUNT(*) FROM links WHERE user_id=? AND health_status='redirected'",
    ];
    foreach ($queries as $k=>$sql) { $s=$db->prepare($sql); $s->execute([$uid]); $stats[$k]=(int)$s->fetchColumn(); }
    return $stats;
}

function merge_duplicate_links(PDO $db, int $uid): int
{
    $g = $db->prepare("SELECT normalized_url FROM links WHERE user_id=? AND normalized_url<>'' GROUP BY normalized_url HAVING COUNT(*)>1");
    $g->execute([$uid]);
    $groups = $g->fetchAll();
    $removed = 0;
    $db->beginTransaction();
    try {
        foreach ($groups as $group) {
            $norm = (string)$group['normalized_url'];
            $s = $db->prepare('SELECT * FROM links WHERE user_id=? AND normalized_url=? ORDER BY is_favorite DESC,click_count DESC,CASE WHEN last_opened_at IS NULL THEN 1 ELSE 0 END,last_opened_at DESC,updated_at DESC,id DESC');
            $s->execute([$uid,$norm]);
            $rows = $s->fetchAll();
            if (count($rows) < 2) continue;
            $keep = array_shift($rows);
            $keepId = (int)$keep['id'];
            $sumClicks = (int)$keep['click_count'];
            $favorite = (int)$keep['is_favorite'];
            $lastOpened = (string)($keep['last_opened_at'] ?? '');
            $folder = (string)$keep['folder'];
            $desc = (string)$keep['description'];
            $allTags = get_link_tags($db,$keepId);
            foreach ($rows as $row) {
                $sumClicks += (int)$row['click_count'];
                $favorite = max($favorite,(int)$row['is_favorite']);
                if ((string)($row['last_opened_at']??'') > $lastOpened) $lastOpened = (string)$row['last_opened_at'];
                if ($folder === '' && (string)$row['folder'] !== '') $folder = (string)$row['folder'];
                if ($desc === '' && (string)$row['description'] !== '') $desc = (string)$row['description'];
                $allTags = array_merge($allTags,get_link_tags($db,(int)$row['id']));
                $db->prepare('DELETE FROM links WHERE id=? AND user_id=?')->execute([(int)$row['id'],$uid]);
                $removed++;
            }
            $db->prepare('UPDATE links SET click_count=?,is_favorite=?,last_opened_at=?,folder=?,description=?,updated_at=? WHERE id=? AND user_id=?')
               ->execute([$sumClicks,$favorite,$lastOpened!==''?$lastOpened:null,$folder,$desc,now(),$keepId,$uid]);
            save_link_tags($db,$uid,$keepId,$allTags);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return $removed;
}

function organize_existing_links(PDO $db, int $uid): array
{
    $s = $db->prepare('SELECT id,title,url,folder,link_type FROM links WHERE user_id=? ORDER BY id');
    $s->execute([$uid]);
    $rows = $s->fetchAll();
    $updated = 0; $tracking = 0; $classified = 0;
    $u = $db->prepare('UPDATE links SET url=?,normalized_url=?,link_type=? WHERE id=? AND user_id=?');
    $db->beginTransaction();
    try {
        foreach ($rows as $r) {
            $oldUrl = (string)$r['url'];
            $clean = strip_tracking_parameters($oldUrl);
            if ($clean === '') continue;
            if ($clean !== $oldUrl) $tracking++;
            [$suggested,$tags] = auto_classify_link((string)$r['title'],$clean,(string)$r['folder']);
            $type = (string)$r['link_type'];
            if (in_array($type,['website','other'],true) && $suggested !== 'website') { $type=$suggested; $classified++; }
            $u->execute([$clean,normalized_link_url($clean),$type,(int)$r['id'],$uid]);
            $existingTags = get_link_tags($db,(int)$r['id']);
            save_link_tags($db,$uid,(int)$r['id'],array_merge($existingTags,$tags));
            $updated++;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['updated'=>$updated,'tracking'=>$tracking,'classified'=>$classified];
}

// v1.2.12 — safe server-side metadata preview for smart bookmark creation.
function fetch_link_metadata(string $url, int $timeout = 8): array
{
    if (!function_exists('curl_init')) return ['ok'=>false,'error'=>'افزونه cURL روی PHP فعال نیست.'];
    $current = normalize_http_url($url);
    if ($current === '') return ['ok'=>false,'error'=>'آدرس معتبر نیست.'];
    $html = ''; $contentType = ''; $status = 0;
    for ($hop=0; $hop<4; $hop++) {
        $p=parse_url($current);$scheme=strtolower((string)($p['scheme']??''));$host=(string)($p['host']??'');$port=(int)($p['port']??($scheme==='https'?443:80));
        if(!in_array($scheme,['http','https'],true)||!in_array($port,[80,443],true)) return ['ok'=>false,'error'=>'این نشانی برای واکشی سروری مجاز نیست.'];
        $ips=resolve_public_host($host); if(!$ips) return ['ok'=>false,'error'=>'دامنه به IP عمومی قابل‌اعتماد resolve نشد.'];
        $resolveIp=str_contains($ips[0],':')?'['.$ips[0].']':$ips[0];
        $headers=[];$body='';$max=650000;$tooLarge=false;
        $ch=curl_init($current);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>min(5,$timeout),CURLOPT_TIMEOUT=>$timeout,
            CURLOPT_USERAGENT=>'MiniNote-Metadata/1.2 (+personal bookmark preview)',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
            CURLOPT_RESOLVE=>[$host.':'.$port.':'.$resolveIp],CURLOPT_ENCODING=>'',
            CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$headers){$len=strlen($line);$pos=strpos($line,':');if($pos!==false)$headers[strtolower(trim(substr($line,0,$pos)))]=trim(substr($line,$pos+1));return $len;},
            CURLOPT_WRITEFUNCTION=>function($ch,$data)use(&$body,$max,&$tooLarge){if(strlen($body)+strlen($data)>$max){$tooLarge=true;return 0;}$body.=$data;return strlen($data);},
        ]);
        $transferOk=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);$err=curl_error($ch);curl_close($ch);if($tooLarge)return ['ok'=>false,'error'=>'پاسخ سایت از سقف امن بیشتر بود.'];if($transferOk===false)return ['ok'=>false,'error'=>$err?:'سایت پاسخ نداد.'];
        if($status>=300&&$status<400&&!empty($headers['location'])){$next=resolve_relative_url($current,(string)$headers['location']);if($next===''||$next===$current)break;$current=$next;continue;}
        if($status===0)return ['ok'=>false,'error'=>$err?:'سایت پاسخ نداد.'];
        $html=$body;break;
    }
    if($status<200||$status>=400)return ['ok'=>false,'error'=>'سایت با HTTP '.$status.' پاسخ داد.','status'=>$status,'final_url'=>$current];
    if($html==='')return ['ok'=>false,'error'=>'محتوای صفحه قابل دریافت نبود.','status'=>$status,'final_url'=>$current];
    $head=$html;
    if(preg_match('~<head\b[^>]*>(.*?)</head>~is',$html,$m))$head=$m[1];
    $decode=function(string $v):string{$v=html_entity_decode(strip_tags($v),ENT_QUOTES|ENT_HTML5,'UTF-8');$v=preg_replace('/\s+/u',' ',trim($v))??trim($v);return text_substr($v,0,500);};
    $meta=function(string $property)use($head,$decode):string{
        $q=preg_quote($property,'~');
        if(preg_match('~<meta\b[^>]*(?:property|name)=["\']'.$q.'["\'][^>]*content=["\']([^"\']*)["\'][^>]*>~is',$head,$m)||preg_match('~<meta\b[^>]*content=["\']([^"\']*)["\'][^>]*(?:property|name)=["\']'.$q.'["\'][^>]*>~is',$head,$m))return $decode($m[1]);
        return '';
    };
    $title=$meta('og:title');if($title===''&&preg_match('~<title\b[^>]*>(.*?)</title>~is',$head,$m))$title=$decode($m[1]);
    $description=$meta('og:description');if($description==='')$description=$meta('description');
    $favicon='';
    if(preg_match('~<link\b[^>]*rel=["\'][^"\']*(?:icon|shortcut icon)[^"\']*["\'][^>]*href=["\']([^"\']+)["\'][^>]*>~is',$head,$m)||preg_match('~<link\b[^>]*href=["\']([^"\']+)["\'][^>]*rel=["\'][^"\']*(?:icon|shortcut icon)[^"\']*["\'][^>]*>~is',$head,$m))$favicon=resolve_relative_url($current,html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if($favicon===''){$parts=parse_url($current);if($parts&&!empty($parts['host']))$favicon=($parts['scheme']??'https').'://'.$parts['host'].'/favicon.ico';}
    [$type,$tags]=auto_classify_link(trim($title.' '.$description),$current,'');
    $folderMap=['ai'=>'هوش مصنوعی','music'=>'موسیقی','film'=>'فیلم و سریال','software'=>'نرم‌افزار','webdev'=>'توسعه وب','wordpress'=>'وردپرس','design'=>'طراحی و تصویر','tool'=>'ابزار آنلاین','security'=>'امنیت','server'=>'سرور و شبکه','news'=>'خبر و رسانه','knowledge'=>'دانش و مرجع','wikipedia'=>'ویکی‌پدیا','education'=>'آموزش','social'=>'شبکه اجتماعی','download'=>'دانلود و آپلود','store'=>'فروشگاه','entertainment'=>'سرگرمی','personal'=>'شخصی','docs'=>'مستندات','website'=>'سایت','other'=>'سایر'];
    return ['ok'=>true,'url'=>$current,'title'=>$title,'description'=>$description,'favicon'=>$favicon,'link_type'=>$type,'folder'=>$folderMap[$type]??'سایر','tags'=>$tags,'status'=>$status,'content_type'=>$contentType];
}


function ensure_user_link_types(PDO $db,int $uid): void {
 $q=$db->prepare('SELECT COUNT(*) FROM link_type_definitions WHERE user_id=?');$q->execute([$uid]);if((int)$q->fetchColumn()>0)return;
 $src=$db->query('SELECT type_key,label,icon FROM link_type_definitions WHERE user_id=0 ORDER BY id');$ins=$db->prepare('INSERT OR IGNORE INTO link_type_definitions(user_id,type_key,label,icon,is_system,created_at) VALUES(?,?,?,?,0,?)');foreach($src?:[] as$r)$ins->execute([$uid,$r['type_key'],$r['label'],$r['icon'],now()]);
}
function link_folders(PDO $db,int $uid): array {
 $db->prepare("INSERT OR IGNORE INTO link_folder_definitions(user_id,name,position,is_archived,created_at,updated_at) SELECT user_id,folder,0,0,MIN(created_at),MAX(updated_at) FROM links WHERE user_id=? AND TRIM(folder)<>'' GROUP BY user_id,folder")->execute([$uid]);$q=$db->prepare('SELECT * FROM link_folder_definitions WHERE user_id=? AND is_archived=0 ORDER BY position,name');$q->execute([$uid]);return $q->fetchAll();
}
function ensure_link_folder(PDO $db,int $uid,string $name): void {$name=trim($name);if($name==='')return;$q=$db->prepare('SELECT COALESCE(MAX(position),-1)+1 FROM link_folder_definitions WHERE user_id=?');$q->execute([$uid]);$db->prepare('INSERT OR IGNORE INTO link_folder_definitions(user_id,name,position,is_archived,created_at,updated_at) VALUES(?,?,?,0,?,?)')->execute([$uid,$name,(int)$q->fetchColumn(),now(),now()]);}

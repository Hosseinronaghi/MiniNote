<?php
function now(): string { return date('Y-m-d H:i:s'); }

function text_len(string $value): int
{
    if (function_exists('mb_strlen')) return mb_strlen($value, 'UTF-8');
    $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($chars) ? count($chars) : strlen($value);
}

function text_substr(string $value, int $start, int $length): string
{
    if (function_exists('mb_substr')) return mb_substr($value, $start, $length, 'UTF-8');
    $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars)) return substr($value, $start, $length);
    return implode('', array_slice($chars, $start, $length));
}
function e(?string $value): string { return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8'); }

function url(string $page = 'dashboard', array $params = []): string
{
    $query = array_merge(['page' => $page], $params);
    return 'index.php?' . http_build_query($query);
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf'] ?? ($_POST['csrf_token'] ?? '');
    if (!is_string($token)||$token==='' || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(419);
        exit('درخواست نامعتبر است. صفحه را تازه‌سازی کنید.');
    }
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

function request_int(string $key): int { return max(0, (int)($_GET[$key] ?? 0)); }

function owned_row(PDO $db, string $table, int $id, int $userId): ?array
{
    $allowed = ['notes','checklists','projects','workflow_templates','links'];
    if (!in_array($table, $allowed, true)) return null;
    $stmt = $db->prepare("SELECT * FROM {$table} WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $userId]);
    return $stmt->fetch() ?: null;
}

function checklist_progress(PDO $db, int $checklistId): array
{
    $stmt = $db->prepare('SELECT COUNT(*) total, SUM(CASE WHEN is_done=1 THEN 1 ELSE 0 END) done FROM checklist_items WHERE checklist_id=?');
    $stmt->execute([$checklistId]);
    $row = $stmt->fetch();
    $total = (int)($row['total'] ?? 0);
    $done = (int)($row['done'] ?? 0);
    return [$done, $total, $total ? (int)round(($done / $total) * 100) : 0];
}

function checklist_item_tree_rows(array $rows): array
{
    foreach ($rows as &$row) $row['parent_stage_id'] = (int)($row['parent_item_id'] ?? 0);
    unset($row);
    return project_stage_tree_rows($rows);
}

function recalc_checklist_item_completion(PDO $db, int $itemId, bool $bubble = true, int $expectedChecklistId = 0, array $visited = []): void
{
    if ($itemId <= 0 || isset($visited[$itemId])) return;
    $visited[$itemId] = true;
    $q=$db->prepare('SELECT id,checklist_id,parent_item_id,is_done FROM checklist_items WHERE id=?');
    $q->execute([$itemId]); $item=$q->fetch(); if(!$item) return;
    $checklistId=(int)$item['checklist_id'];
    if($expectedChecklistId>0 && $checklistId!==$expectedChecklistId) return;
    if($expectedChecklistId<=0) $expectedChecklistId=$checklistId;
    $c=$db->prepare('SELECT COUNT(*) total,SUM(CASE WHEN is_done=1 THEN 1 ELSE 0 END) done FROM checklist_items WHERE parent_item_id=? AND checklist_id=?');
    $c->execute([$itemId,$checklistId]); $r=$c->fetch() ?: [];
    $total=(int)($r['total']??0);
    if($total>0){
        $done=((int)($r['done']??0)===$total);
        if(($done?1:0)!==(int)$item['is_done']){
            $db->prepare('UPDATE checklist_items SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$done?1:0,$done?now():null,now(),$itemId]);
        }
    }
    $parent=(int)($item['parent_item_id']??0);
    if($bubble && $parent>0) recalc_checklist_item_completion($db,$parent,true,$expectedChecklistId,$visited);
}

function project_progress(PDO $db, int $projectId): array
{
    if(function_exists("project_completion_metrics")){$m=project_completion_metrics($db,$projectId);return [$m["done"],$m["total"],$m["percent"]];}
    $stmt = $db->prepare('SELECT COUNT(*) total, SUM(CASE WHEN is_done=1 THEN 1 ELSE 0 END) done, SUM(CASE WHEN weight>0 THEN weight ELSE 1 END) total_weight, SUM(CASE WHEN is_done=1 THEN CASE WHEN weight>0 THEN weight ELSE 1 END ELSE 0 END) done_weight FROM project_stages WHERE project_id=?');
    $stmt->execute([$projectId]);
    $row = $stmt->fetch() ?: [];
    $total = (int)($row['total'] ?? 0);
    $done = (int)($row['done'] ?? 0);
    $tw = (float)($row['total_weight'] ?? 0);
    $dw = (float)($row['done_weight'] ?? 0);
    return [$done, $total, $tw > 0 ? (int)round(($dw / $tw) * 100) : 0];
}

function fa_date(?string $date): string
{
    if (!$date) return '';
    $ts = strtotime($date);
    if ($ts === false) return '';
    [$jy,$jm,$jd] = gregorian_to_jalali((int)date('Y',$ts),(int)date('n',$ts),(int)date('j',$ts));
    return sprintf('%04d/%02d/%02d %02d:%02d',$jy,$jm,$jd,(int)date('H',$ts),(int)date('i',$ts));
}

function fa_digits(string|int|float|null $value): string
{
    return strtr((string)$value,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}

function fa_weekday(?int $ts=null): string
{
    $ts ??= time();
    $map=['Sunday'=>'یکشنبه','Monday'=>'دوشنبه','Tuesday'=>'سه‌شنبه','Wednesday'=>'چهارشنبه','Thursday'=>'پنجشنبه','Friday'=>'جمعه','Saturday'=>'شنبه'];
    return $map[date('l',$ts)] ?? '';
}

function jalali_today_label(): string
{
    return fa_weekday().' '.fa_digits(jalali_date_only(date('Y-m-d')));
}

function normalize_reminder_at(string $dateValue,string $timeValue=''): ?string
{
    $date=normalize_jalali_or_gregorian_date(trim($dateValue));
    if($date==='') return null;
    $time=trim(strtr($timeValue,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
    if($time==='' || !preg_match('/^(?:[01]?\d|2[0-3]):[0-5]\d$/',$time)) $time='09:00';
    return $date.' '.$time.':00';
}

function normalize_http_url(?string $value): string
{
    $value = trim((string)$value);
    if ($value === '') return '';
    if (preg_match('/[\x00-\x1F\x7F]/', $value)) return '';
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $value) && !preg_match('~^https?://~i', $value)) return '';
    if (!preg_match('~^https?://~i', $value)) $value = 'https://' . $value;
    $parts = parse_url($value);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) || empty($parts['host'])) return '';
    if (isset($parts['user']) || isset($parts['pass'])) return '';
    $host=(string)$parts['host'];
    if (str_contains($host,'\\') || str_contains($host,'%') || preg_match('/[\s\/?#@]/u',$host) || text_len($host)>253) return '';
    if (isset($parts['port']) && ((int)$parts['port']<1 || (int)$parts['port']>65535)) return '';
    return $value;
}

function external_url_link_html(?string $value,string $label=''): string
{
    $original=(string)$value;$safe=normalize_http_url($original);$text=$label!==''?$label:($safe!==''?$safe:$original);
    if($safe==='')return e($text);
    return '<a href="'.e($safe).'" target="_blank" rel="noopener noreferrer">'.e($text).'</a>';
}


function normalize_project_date(string $value): string
{
    return normalize_jalali_or_gregorian_date($value);
}

function note_default_categories(): array
{
    return ['عمومی','شخصی','کاری','ایده‌ها','پژوهش','آموزش و یادگیری','مرجع','روزانه','نوشتن و محتوا'];
}

function project_default_categories(): array
{
    return ['عمومی','شخصی','کاری','وب‌سایت','نرم‌افزار و اپ','زیرساخت و سرور','محتوا','پژوهش','نگهداری و پشتیبانی'];
}

function normalize_content_category(?string $value): string
{
    $value = trim((string)$value);
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return text_substr($value !== '' ? $value : 'عمومی', 0, 80);
}

function project_types(): array
{
    return [
        'website' => ['سایت', '◎'],
        'webapp' => ['وب‌اپ', '◫'],
        'app' => ['اپ موبایل', '▱'],
        'software' => ['نرم‌افزار', '⌘'],
        'desktop' => ['نرم‌افزار دسکتاپ', '▣'],
        'store' => ['فروشگاه', '◇'],
        'plugin' => ['افزونه', '⬡'],
        'theme' => ['قالب / پوسته', '◈'],
        'api' => ['API / سرویس', '⇄'],
        'bot' => ['ربات / اتوماسیون', '⚙'],
        'game' => ['بازی', '✦'],
        'server' => ['سرور / زیرساخت', '▦'],
        'content' => ['محتوا / رسانه', '✎'],
        'research' => ['پژوهش / مستندات', '⌁'],
        'other' => ['سایر', '◆'],
    ];
}

function project_type_label(string $type): string
{
    $types = project_types();
    return $types[$type][0] ?? $types['other'][0];
}

function project_type_icon(string $type): string
{
    $types = project_types();
    return $types[$type][1] ?? $types['other'][1];
}



function ini_size_to_bytes(string|false $value): int
{
    if ($value === false) return 0;
    $value = trim($value);
    if ($value === '' || $value === '-1') return PHP_INT_MAX;
    if (is_numeric($value)) return max(0, (int)$value);
    $unit = strtolower(substr($value, -1));
    $number = (float)$value;
    return match ($unit) {
        'g' => (int)round($number * 1024 * 1024 * 1024),
        'm' => (int)round($number * 1024 * 1024),
        'k' => (int)round($number * 1024),
        default => max(0, (int)$number),
    };
}

function effective_project_upload_limit_bytes(array $config): int
{
    $app = max(1, (int)($config['max_project_file_mb'] ?? $config['max_project_zip_mb'] ?? 100)) * 1024 * 1024;
    $upload = ini_size_to_bytes(ini_get('upload_max_filesize'));
    $post = ini_size_to_bytes(ini_get('post_max_size'));
    // Keep a little room for multipart/form fields when post_max_size is the tightest limit.
    if ($post !== PHP_INT_MAX && $post > 1024 * 1024) $post -= 512 * 1024;
    $limits = array_filter([$app, $upload, $post], static fn($v) => $v > 0);
    return $limits ? min($limits) : $app;
}

function effective_library_upload_limit_bytes(array $config): int
{
    $app=max(1,(int)($config['max_library_file_mb']??100))*1024*1024;
    $upload=ini_size_to_bytes(ini_get('upload_max_filesize'));$post=ini_size_to_bytes(ini_get('post_max_size'));
    if($post!==PHP_INT_MAX&&$post>1024*1024)$post-=512*1024;
    $limits=array_filter([$app,$upload,$post],static fn($v)=>$v>0);
    return $limits?min($limits):$app;
}

function upload_error_message(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_OK => 'بدون خطا',
        UPLOAD_ERR_INI_SIZE => 'حجم فایل از upload_max_filesize هاست بیشتر است.',
        UPLOAD_ERR_FORM_SIZE => 'حجم فایل از محدودیت فرم بیشتر است.',
        UPLOAD_ERR_PARTIAL => 'فایل فقط به‌صورت ناقص به سرور رسیده است.',
        UPLOAD_ERR_NO_FILE => 'هیچ فایلی انتخاب نشده است.',
        UPLOAD_ERR_NO_TMP_DIR => 'پوشه موقت PHP روی سرور در دسترس نیست.',
        UPLOAD_ERR_CANT_WRITE => 'PHP نتوانست فایل را روی دیسک سرور بنویسد.',
        UPLOAD_ERR_EXTENSION => 'یکی از افزونه‌های PHP آپلود را متوقف کرده است.',
        default => 'خطای ناشناخته هنگام آپلود (کد '.$code.').',
    };
}

function project_upload_status(array $config): array
{
    $dir = $config['upload_path'] ?? (($config['data_path'] ?? dirname(__DIR__)) . '/uploads/projects');
    $exists = is_dir($dir);
    $writable = $exists ? is_writable($dir) : is_writable(dirname($dir));
    return [
        // Chunked upload uses php://input and is not limited by the whole-file multipart limit.
        'chunked_enabled' => true,
        'fallback_enabled' => filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOL),
        'upload_max' => ini_get('upload_max_filesize') ?: 'نامشخص',
        'post_max' => ini_get('post_max_size') ?: 'نامشخص',
        'effective_bytes' => max(1, (int)($config['max_project_file_mb'] ?? $config['max_project_zip_mb'] ?? 100)) * 1024 * 1024,
        'fallback_bytes' => effective_project_upload_limit_bytes($config),
        'dir_writable' => $writable,
    ];
}

function format_bytes(int $bytes): string
{
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1073741824, 2) . ' GB';
}

function safe_filename(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? 'file';
    $name=text_substr(trim($name),0,180);
    return $name !== '' ? $name : 'file';
}



function allowed_upload_extensions(): array
{
    return [
        // archives
        'zip','rar','7z','tar','gz','tgz','bz2','xz',
        // documents / data
        'pdf','doc','docx','xls','xlsx','ppt','pptx','odt','ods','odp','rtf','txt','md','csv','tsv','json','xml','yaml','yml','sql',
        // images
        'jpg','jpeg','png','webp','gif','svg','bmp','ico','tif','tiff',
        // audio
        'mp3','wav','m4a','aac','ogg','oga','flac','opus',
        // video
        'mp4','webm','mov','m4v','avi','mkv','mpeg','mpg',
        // source / text project files (stored outside web root and downloaded as attachment)
        'html','htm','css','js','mjs','ts','tsx','jsx','php','py','rb','go','java','kt','kts','swift','dart','c','h','cpp','hpp','cs','sh','ps1txt','env','ini','conf','toml','log',
        // design / misc common project assets
        'psd','ai','eps','fig','sketch','ttf','otf','woff','woff2'
    ];
}

function blocked_upload_extensions(): array
{
    return ['exe','msi','msp','bat','cmd','com','scr','pif','cpl','jar','apk','aab','app','dmg','pkg','deb','rpm','ps1','vbs','vbe','wsf','wsh','hta','reg','lnk','dll','so','bin'];
}

function mime_preferred_extension(string $mime): string
{
    $mime=strtolower(trim(explode(';',$mime,2)[0] ?? ''));
    return match($mime){
        'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','image/svg+xml'=>'svg','image/bmp'=>'bmp','image/tiff'=>'tiff',
        'audio/mpeg'=>'mp3','audio/wav','audio/x-wav'=>'wav','audio/mp4','audio/x-m4a'=>'m4a','audio/aac'=>'aac','audio/ogg'=>'ogg','audio/flac'=>'flac','audio/opus'=>'opus',
        'video/mp4'=>'mp4','video/webm'=>'webm','video/quicktime'=>'mov','video/x-m4v'=>'m4v','video/x-msvideo'=>'avi','video/x-matroska'=>'mkv','video/mpeg'=>'mpeg',
        'application/pdf'=>'pdf','text/plain'=>'txt',
        default=>''
    };
}

function validate_managed_upload(string $path, string $originalName): array
{
    $name=safe_filename($originalName);
    $mime='application/octet-stream';
    if(is_file($path) && function_exists('finfo_open')){
        $fi=@finfo_open(FILEINFO_MIME_TYPE);
        if($fi){$det=@finfo_file($fi,$path);if(is_string($det)&&$det!=='')$mime=$det;@finfo_close($fi);}
    }
    $ext=strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    // Android/WebView file pickers may expose a content:// URI or an opaque numeric
    // filename. In that case derive a safe extension from the actual file MIME.
    if($ext==='' || str_contains(strtolower($originalName),'content://')){
        $derived=mime_preferred_extension($mime);
        if($derived!==''){
            $ext=$derived;
            $stem=pathinfo($name,PATHINFO_FILENAME);
            if($stem==='' || ctype_digit($stem) || str_contains(strtolower($originalName),'content://'))$stem='media-'.date('Ymd-His');
            $name=$stem.'.'.$ext;
        }
    }
    if($ext==='' || in_array($ext,blocked_upload_extensions(),true) || !in_array($ext,allowed_upload_extensions(),true)) {
        throw new RuntimeException('نوع فایل .'.($ext?:'بدون پسوند').' مجاز نیست.');
    }
    // Never allow server/executable MIME families even when the extension looks harmless.
    $dangerMimes=['application/x-msdownload','application/x-dosexec','application/x-ms-installer','application/x-sh','application/x-executable'];
    if(in_array(strtolower($mime),$dangerMimes,true)) throw new RuntimeException('نوع محتوای فایل اجرایی/پرخطر تشخیص داده شد و مجاز نیست.');
    return ['name'=>$name,'ext'=>$ext,'mime'=>$mime];
}

function managed_file_icon(string $ext): string
{
    $ext=strtolower($ext);
    if(in_array($ext,['jpg','jpeg','png','webp','gif','svg','bmp','ico','tif','tiff'],true)) return 'IMG';
    if(in_array($ext,['mp3','wav','m4a','aac','ogg','oga','flac','opus'],true)) return 'AUD';
    if(in_array($ext,['mp4','webm','mov','m4v','avi','mkv','mpeg','mpg'],true)) return 'VID';
    if(in_array($ext,['zip','rar','7z','tar','gz','tgz','bz2','xz'],true)) return 'ARC';
    if(in_array($ext,['pdf','doc','docx','xls','xlsx','ppt','pptx','odt','ods','odp','rtf'],true)) return 'DOC';
    if(in_array($ext,['html','htm','css','js','mjs','ts','tsx','jsx','php','py','rb','go','java','kt','kts','swift','dart','c','h','cpp','hpp','cs','sql','json','xml','yaml','yml'],true)) return 'CODE';
    return strtoupper(substr($ext?:'FILE',0,4));
}

function file_category_from_ext(string $ext): string
{
    $icon=managed_file_icon($ext);
    return match($icon){'IMG'=>'image','AUD'=>'audio','VID'=>'video','ARC'=>'archive','DOC'=>'document','CODE'=>'code',default=>'other'};
}

function ensure_upload_dir(array $config): string
{
    $path = $config['upload_path'] ?? (($config['data_path'] ?? dirname(__DIR__)) . '/uploads/projects');
    if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('پوشه نگهداری فایل‌های پروژه ساخته نشد.');
    }
    if (!is_writable($path)) {
        throw new RuntimeException('پوشه نگهداری فایل‌های پروژه قابل نوشتن نیست.');
    }
    return rtrim($path, '/\\');
}

function managed_upload_path(array $config, string $storedName, bool $requireExisting = true): ?string
{
    // Database values are not treated as paths. This also contains damage from
    // a malformed legacy/imported database instead of allowing path traversal.
    if ($storedName === '' || str_contains($storedName, '/') || str_contains($storedName, '\\') ||
        str_starts_with($storedName, '.') || preg_match('/[\x00-\x1F\x7F]/', $storedName)) return null;
    $root = realpath(ensure_upload_dir($config));
    if ($root === false) return null;
    $candidate = $root . DIRECTORY_SEPARATOR . $storedName;
    if (!file_exists($candidate)) return $requireExisting ? null : $candidate;
    if (is_link($candidate) || !is_file($candidate)) return null;
    $real = realpath($candidate);
    return $real !== false && storage_path_inside($real, $root) ? $real : null;
}

// v1.2.9 — Jalali dates, rich-note sanitation, checklist completion and public sharing.
function gregorian_to_jalali(int $gy, int $gm, int $gd): array
{
    $gdm = [0,31,59,90,120,151,181,212,243,273,304,334];
    $gy2 = $gm > 2 ? $gy + 1 : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $gdm[$gm - 1];
    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return [$jy, $jm, $jd];
}

function jalali_to_gregorian(int $jy, int $jm, int $jd): array
{
    $jy += 1595;
    $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $jd + ($jm < 7 ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;
    if ($days > 36524) {
        $gy += 100 * intdiv(--$days, 36524);
        $days %= 36524;
        if ($days >= 365) $days++;
    }
    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $gy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    $gd = $days + 1;
    $sal_a = [0,31,((($gy % 4 === 0) && ($gy % 100 !== 0)) || ($gy % 400 === 0)) ? 29 : 28,31,30,31,30,31,31,30,31,30,31];
    for ($gm = 1; $gm <= 12 && $gd > $sal_a[$gm]; $gm++) $gd -= $sal_a[$gm];
    return [$gy, $gm, $gd];
}

function jalali_date_only(?string $date): string
{
    if (!$date) return '';
    $ts = strtotime($date);
    if ($ts === false) return '';
    [$jy,$jm,$jd] = gregorian_to_jalali((int)date('Y',$ts),(int)date('n',$ts),(int)date('j',$ts));
    return sprintf('%04d/%02d/%02d',$jy,$jm,$jd);
}

function jalali_is_leap_year(int $year): bool
{
    [$gy1,$gm1,$gd1]=jalali_to_gregorian($year,1,1);
    [$gy2,$gm2,$gd2]=jalali_to_gregorian($year+1,1,1);
    $start=gmmktime(0,0,0,$gm1,$gd1,$gy1);$next=gmmktime(0,0,0,$gm2,$gd2,$gy2);
    return $start!==false&&$next!==false&&($next-$start)===366*86400;
}

function normalize_jalali_or_gregorian_date(string $value): string
{
    $value = strtr($value, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $value = trim(str_replace('-', '/', $value));
    if ($value === '') return '';
    if (!preg_match('~^(\d{4})/(\d{1,2})/(\d{1,2})$~', $value, $m)) return '';
    $y=(int)$m[1]; $mo=(int)$m[2]; $d=(int)$m[3];
    if ($y >= 1700) return checkdate($mo,$d,$y) ? sprintf('%04d-%02d-%02d',$y,$mo,$d) : '';
    if ($y < 1200 || $mo < 1 || $mo > 12 || $d < 1) return '';
    $maxDay=$mo<=6?31:($mo<=11?30:(jalali_is_leap_year($y)?30:29));
    if ($d > $maxDay) return '';
    [$gy,$gm,$gd] = jalali_to_gregorian($y,$mo,$d);
    return checkdate($gm,$gd,$gy) ? sprintf('%04d-%02d-%02d',$gy,$gm,$gd) : '';
}

function sanitize_note_html(string $html): string
{
    $html = trim($html);
    if ($html === '') return '';
    $html = preg_replace('~<(script|style|iframe|object|embed)[^>]*>.*?</\\1>~is', '', $html) ?? '';
    $html = strip_tags($html, '<p><br><strong><b><em><i><u><h2><h3><ul><ol><li><blockquote><a>');
    // Strip all attributes from normal formatting tags.
    $html = preg_replace('~<(p|br|strong|b|em|i|u|h2|h3|ul|ol|li|blockquote)\\b[^>]*>~i', '<$1>', $html) ?? $html;
    // Rebuild every opening anchor. This also handles unquoted href values and
    // guarantees that event/style attributes can never survive sanitization.
    $html = preg_replace_callback('~<a\\b([^>]*)>~is', static function(array $m): string {
        $raw='';
        if (preg_match('~\\bhref\\s*=\\s*(?:"([^"]*)"|\\\'([^\\\']*)\\\'|([^\\s"\\\'=<>`]+))~is',(string)$m[1],$hrefMatch)) {
            $double=(string)($hrefMatch[1]??'');$single=(string)($hrefMatch[2]??'');$raw=$double!==''?$double:($single!==''?$single:(string)($hrefMatch[3]??''));
        }
        $href = normalize_http_url(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $href !== '' ? '<a href="'.e($href).'" target="_blank" rel="noopener noreferrer">' : '<a>';
    }, $html) ?? $html;
    return trim($html);
}

function safe_inline_mime(string $mime): bool
{
    $mime=strtolower(trim(explode(';',$mime,2)[0]));
    return in_array($mime,[
        'image/jpeg','image/png','image/gif','image/webp','image/avif','image/bmp',
        'audio/mpeg','audio/ogg','audio/wav','audio/x-wav','audio/webm','audio/mp4','audio/aac','audio/flac','audio/x-m4a',
        'video/mp4','video/webm','video/ogg','video/quicktime'
    ],true);
}

function note_body_html(string $body): string
{
    $body = trim($body);
    if ($body === '') return '';
    if (preg_match('~<(p|br|strong|b|em|i|u|h2|h3|ul|ol|li|blockquote|a)\\b~i', $body)) return sanitize_note_html($body);
    return nl2br(e($body));
}

function note_plain_text(string $body): string
{
    $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\\s+/u', ' ', $text) ?? $text);
}

function sync_checklist_completion(PDO $db, int $checklistId): void
{
    if(function_exists('favorites_complete_tasks'))favorites_complete_tasks($db,'checklist',$checklistId);
    $s=$db->prepare('SELECT COUNT(*) total, SUM(CASE WHEN is_done=1 THEN 1 ELSE 0 END) done FROM checklist_items WHERE checklist_id=?');
    $s->execute([$checklistId]); $r=$s->fetch() ?: [];
    $total=(int)($r['total']??0); $done=(int)($r['done']??0);
    if ($total > 0 && $done === $total) {
        $db->prepare('UPDATE checklists SET completed_at=COALESCE(completed_at,?),updated_at=? WHERE id=?')->execute([now(),now(),$checklistId]);
    } else {
        $db->prepare('UPDATE checklists SET completed_at=NULL,updated_at=? WHERE id=?')->execute([now(),$checklistId]);
    }
}

function share_entity_types(): array
{
    return ['note'=>'notes','checklist'=>'checklists','project'=>'projects'];
}

function share_entity_owned(PDO $db, int $uid, string $type, int $id): bool
{
    $map=share_entity_types(); if (!isset($map[$type])) return false;
    $s=$db->prepare('SELECT 1 FROM '.$map[$type].' WHERE id=? AND user_id=?'); $s->execute([$id,$uid]);
    return (bool)$s->fetchColumn();
}

function public_share_row(PDO $db, int $uid, string $type, int $id): ?array
{
    $s=$db->prepare('SELECT * FROM public_shares WHERE user_id=? AND entity_type=? AND entity_id=? LIMIT 1');
    $s->execute([$uid,$type,$id]); return $s->fetch() ?: null;
}

function make_share_token(): string { return bin2hex(random_bytes(24)); }

function public_share_url(string $token): string
{
    return app_base_url().'/share/'.rawurlencode($token);
}

function share_back_url(string $type, int $id): string
{
    return url($type, ['id'=>$id]);
}


function reminder_display(?string $value): string
{
    if (!$value) return '';
    $ts=strtotime($value); if($ts===false) return '';
    $date=fa_digits(jalali_date_only(date('Y-m-d',$ts)));
    $time=fa_digits(date('H:i',$ts));
    return $date.'، ساعت '.$time;
}

function user_note_categories(PDO $db,int $uid,bool $includeArchived=false): array
{
    $where=$includeArchived?'':' AND is_archived=0';
    $q=$db->prepare('SELECT * FROM note_categories WHERE user_id=?'.$where.' ORDER BY position,name');$q->execute([$uid]);$rows=$q->fetchAll();
    if(!$rows && !$includeArchived){
        $ins=$db->prepare('INSERT OR IGNORE INTO note_categories(user_id,name,position,is_archived,created_at,updated_at) VALUES(?,?,?,0,?,?)');
        foreach(note_default_categories() as $i=>$name)$ins->execute([$uid,$name,$i,now(),now()]);
        $q=$db->prepare('SELECT * FROM note_categories WHERE user_id=? AND is_archived=0 ORDER BY position,name');$q->execute([$uid]);$rows=$q->fetchAll();
    }
    return $rows;
}

function infer_manual_file_device(string $name,string $relative=''): string
{
    $hay=text_lower($relative.' '.$name);
    foreach(['android'=>'Android','apk'=>'Android','windows'=>'Windows','win64'=>'Windows','win32'=>'Windows','macos'=>'macOS','osx'=>'macOS','linux'=>'Linux','ubuntu'=>'Linux','ios'=>'iOS','iphone'=>'iOS'] as $needle=>$label) if(str_contains($hay,$needle)) return $label;
    return 'سایر';
}


/**
 * Unified live-sync engine for template/checklist sources applied to a project stage.
 * Synced rows are mirrors + stable relationship records; source rows stay authoritative
 * until the user explicitly detaches an individual project subitem.
 */
function project_stage_sync_definition(string $kind): array
{
    $defs=[
      'template'=>[
        'link_table'=>'project_stage_template_links','source_owner_col'=>'template_id',
        'source_table'=>'workflow_template_stages','source_owner_fk'=>'template_id','source_id_col'=>'template_stage_id',
        'source_parent_col'=>'parent_stage_id','source_title_col'=>'title',
        'item_table'=>'project_stage_template_items','item_owner_col'=>'template_id','item_parent_col'=>'parent_template_stage_id',
      ],
      'checklist'=>[
        'link_table'=>'project_stage_checklist_links','source_owner_col'=>'checklist_id',
        'source_table'=>'checklist_items','source_owner_fk'=>'checklist_id','source_id_col'=>'checklist_item_id',
        'source_parent_col'=>'parent_item_id','source_title_col'=>'content',
        'item_table'=>'project_stage_checklist_items','item_owner_col'=>'checklist_id','item_parent_col'=>'parent_checklist_item_id',
      ],
    ];
    if(!isset($defs[$kind])) throw new InvalidArgumentException('Unsupported sync kind');
    return $defs[$kind];
}

function reconcile_project_stage_source(PDO $db,int $stageId,string $kind): void
{
    $d=project_stage_sync_definition($kind);
    $q=$db->prepare("SELECT project_id,{$d['source_owner_col']} source_owner_id FROM {$d['link_table']} WHERE stage_id=?");
    $q->execute([$stageId]);$link=$q->fetch();if(!$link)return;
    $pid=(int)$link['project_id'];$ownerId=(int)$link['source_owner_id'];

    $q=$db->prepare("SELECT id,{$d['source_parent_col']} parent_source_id,{$d['source_title_col']} title,description,link_url,position,is_done,completed_at FROM {$d['source_table']} WHERE {$d['source_owner_fk']}=? ORDER BY COALESCE({$d['source_parent_col']},0),position,id");
    $q->execute([$ownerId]);$src=$q->fetchAll();$ids=[];

    $find=$db->prepare("SELECT id,sync_enabled FROM {$d['item_table']} WHERE stage_id=? AND {$d['source_id_col']}=? LIMIT 1");
    $ins=$db->prepare("INSERT INTO {$d['item_table']}(project_id,stage_id,{$d['item_owner_col']},{$d['source_id_col']},{$d['item_parent_col']},title,description,link_url,position,is_done,completed_at,sync_enabled,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $up=$db->prepare("UPDATE {$d['item_table']} SET {$d['item_owner_col']}=?,{$d['item_parent_col']}=?,title=?,description=?,link_url=?,position=?,is_done=?,completed_at=?,updated_at=? WHERE stage_id=? AND {$d['source_id_col']}=? AND sync_enabled=1");
    foreach($src as$r){
        $sid=(int)$r['id'];$ids[]=$sid;$parent=(int)($r['parent_source_id']??0)?:null;
        $find->execute([$stageId,$sid]);$ex=$find->fetch();
        if(!$ex){
            $ins->execute([$pid,$stageId,$ownerId,$sid,$parent,$r['title'],$r['description']??'',$r['link_url']??'',(int)$r['position'],(int)$r['is_done'],$r['completed_at']??null,1,now(),now()]);
        }elseif((int)$ex['sync_enabled']===1){
            $up->execute([$ownerId,$parent,$r['title'],$r['description']??'',$r['link_url']??'',(int)$r['position'],(int)$r['is_done'],$r['completed_at']??null,now(),$stageId,$sid]);
        }
    }
    if($ids){
        $ph=implode(',',array_fill(0,count($ids),'?'));
        $args=array_merge([$stageId,$ownerId],$ids);
        $db->prepare("DELETE FROM {$d['item_table']} WHERE stage_id=? AND {$d['item_owner_col']}=? AND sync_enabled=1 AND ({$d['source_id_col']} IS NULL OR {$d['source_id_col']} NOT IN ($ph))")->execute($args);
    }else{
        $db->prepare("DELETE FROM {$d['item_table']} WHERE stage_id=? AND {$d['item_owner_col']}=? AND sync_enabled=1")->execute([$stageId,$ownerId]);
    }
}

function sync_source_applications(PDO $db,string $kind,int $sourceOwnerId): void
{
    $d=project_stage_sync_definition($kind);
    $q=$db->prepare("SELECT stage_id FROM {$d['link_table']} WHERE {$d['source_owner_col']}=?");$q->execute([$sourceOwnerId]);
    foreach($q as$r){$sid=(int)$r['stage_id'];reconcile_project_stage_source($db,$sid,$kind);recalc_project_stage_completion($db,$sid);}
}

function sync_source_item_applications(PDO $db,string $kind,int $sourceItemId): void
{
    // v1.4.2 incremental path: updating/toggling one source item only updates its
    // existing mirrors. Full reconcile remains reserved for add/delete/reorder/apply.
    $d=project_stage_sync_definition($kind);
    $q=$db->prepare("SELECT id,{$d['source_owner_fk']} source_owner_id,{$d['source_parent_col']} parent_source_id,{$d['source_title_col']} title,description,link_url,position,is_done,completed_at FROM {$d['source_table']} WHERE id=?");
    $q->execute([$sourceItemId]);$src=$q->fetch();if(!$src)return;
    $ownerId=(int)$src['source_owner_id'];$parent=(int)($src['parent_source_id']??0)?:null;
    $q=$db->prepare("SELECT id,stage_id FROM {$d['item_table']} WHERE {$d['source_id_col']}=? AND sync_enabled=1");$q->execute([$sourceItemId]);$mirrors=$q->fetchAll();
    if(!$mirrors)return;
    $up=$db->prepare("UPDATE {$d['item_table']} SET {$d['item_owner_col']}=?,{$d['item_parent_col']}=?,title=?,description=?,link_url=?,position=?,is_done=?,completed_at=?,updated_at=? WHERE id=? AND sync_enabled=1");
    $stages=[];
    foreach($mirrors as$m){$up->execute([$ownerId,$parent,$src['title'],$src['description']??'',$src['link_url']??'',(int)$src['position'],(int)$src['is_done'],$src['completed_at']??null,now(),(int)$m['id']]);$stages[(int)$m['stage_id']]=1;}
    foreach(array_keys($stages) as$stageId)recalc_project_stage_completion($db,(int)$stageId);
}

function sync_source_item_chain_applications(PDO $db,string $kind,int $sourceItemId): void
{
    $d=project_stage_sync_definition($kind);$id=$sourceItemId;$seen=[];
    $parentQ=$db->prepare("SELECT {$d['source_parent_col']} FROM {$d['source_table']} WHERE id=?");
    while($id>0&&!isset($seen[$id])){$seen[$id]=1;sync_source_item_applications($db,$kind,$id);$parentQ->execute([$id]);$id=(int)$parentQ->fetchColumn();}
}

function ensure_project_stage_template_sync(PDO $db,int $stageId): void {reconcile_project_stage_source($db,$stageId,'template');}
function sync_template_applications(PDO $db,int $templateId): void {sync_source_applications($db,'template',$templateId);}
function sync_template_stage_to_project_items(PDO $db,int $templateStageId): void {sync_source_item_applications($db,'template',$templateStageId);}
function sync_checklist_item_to_project_items(PDO $db,int $checklistItemId): void {sync_source_item_chain_applications($db,'checklist',$checklistItemId);}
function sync_project_template_item_from_source(PDO $db,int $itemId): void {
    $q=$db->prepare('SELECT template_stage_id FROM project_stage_template_items WHERE id=? AND sync_enabled=1');$q->execute([$itemId]);$sid=(int)$q->fetchColumn();if($sid>0)sync_source_item_applications($db,'template',$sid);
}
function ensure_project_stage_checklist_sync(PDO $db,int $stageId): void {reconcile_project_stage_source($db,$stageId,'checklist');}
function sync_checklist_applications(PDO $db,int $checklistId): void {sync_source_applications($db,'checklist',$checklistId);}
function snapshot_project_checklist_item(PDO $db,int $itemId): void {
    $q=$db->prepare('SELECT checklist_item_id FROM project_stage_checklist_items WHERE id=? AND sync_enabled=1');$q->execute([$itemId]);$sid=(int)$q->fetchColumn();if($sid>0)sync_source_item_applications($db,'checklist',$sid);
}

// v1.2.31 — unified attachments/media. Media access inherits the containing entity by default.
function media_entity_owner(PDO $db,string $type,int $id,int $uid): bool {
    $map=[
      'project'=>'SELECT id FROM projects WHERE id=? AND user_id=?',
      'template'=>'SELECT id FROM workflow_templates WHERE id=? AND user_id=?',
      'project_stage'=>'SELECT ps.id FROM project_stages ps JOIN projects p ON p.id=ps.project_id WHERE ps.id=? AND p.user_id=?',
      'template_stage'=>'SELECT s.id FROM workflow_template_stages s JOIN workflow_templates t ON t.id=s.template_id WHERE s.id=? AND t.user_id=?',
      'checklist'=>'SELECT id FROM checklists WHERE id=? AND user_id=?',
      'checklist_item'=>'SELECT ci.id FROM checklist_items ci JOIN checklists c ON c.id=ci.checklist_id WHERE ci.id=? AND c.user_id=?',
      'project_template_item'=>'SELECT i.id FROM project_stage_template_items i JOIN projects p ON p.id=i.project_id WHERE i.id=? AND p.user_id=?',
      'project_checklist_item'=>'SELECT i.id FROM project_stage_checklist_items i JOIN projects p ON p.id=i.project_id WHERE i.id=? AND p.user_id=?',
      'note'=>'SELECT id FROM notes WHERE id=? AND user_id=?',
      'project_supplement'=>'SELECT sn.id FROM project_supplemental_notes sn JOIN projects p ON p.id=sn.project_id WHERE sn.id=? AND p.user_id=?'
    ]; if(!isset($map[$type]))return false;$q=$db->prepare($map[$type]);$q->execute([$id,$uid]);return (bool)$q->fetchColumn();
}
function media_entity_return(PDO $db,string $type,int $id): string {
    if($type==='project')return url('project',['id'=>$id]);
    if($type==='template')return url('template',['id'=>$id]);
    if($type==='project_stage'){$q=$db->prepare('SELECT project_id FROM project_stages WHERE id=?');$q->execute([$id]);return url('project',['id'=>(int)$q->fetchColumn()]);}
    if($type==='template_stage'){$q=$db->prepare('SELECT template_id FROM workflow_template_stages WHERE id=?');$q->execute([$id]);return url('template',['id'=>(int)$q->fetchColumn()]);}
    if($type==='checklist')return url('checklist',['id'=>$id]);
    if($type==='checklist_item'){$q=$db->prepare('SELECT checklist_id FROM checklist_items WHERE id=?');$q->execute([$id]);return url('checklist',['id'=>(int)$q->fetchColumn()]);}
    if($type==='project_template_item'){$q=$db->prepare('SELECT project_id FROM project_stage_template_items WHERE id=?');$q->execute([$id]);return url('project',['id'=>(int)$q->fetchColumn()]);}
    if($type==='project_checklist_item'){$q=$db->prepare('SELECT project_id FROM project_stage_checklist_items WHERE id=?');$q->execute([$id]);return url('project',['id'=>(int)$q->fetchColumn()]);}
    if($type==='note')return url('note',['id'=>$id]);
    if($type==='project_supplement'){$q=$db->prepare('SELECT project_id FROM project_supplemental_notes WHERE id=?');$q->execute([$id]);return url('project',['id'=>(int)$q->fetchColumn()]);}
    return url('dashboard');
}
function entity_media_prefetch(PDO $db,array $groups): void {
    $key=spl_object_id($db);
    foreach($groups as $type=>$ids){
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));
        foreach($ids as $id)$GLOBALS['mininote_render_media'][$key][$type][$id]=[];
        foreach(array_chunk($ids,400) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            $q=$db->prepare('SELECT em.*,uf.original_name,uf.file_ext,uf.mime_type,uf.file_size,uf.visibility,uf.share_token,uf.stored_name FROM entity_media_links em JOIN user_files uf ON uf.id=em.file_id WHERE em.entity_type=? AND em.entity_id IN ('.$marks.') ORDER BY em.position,em.id');
            $q->execute([$type,...$chunk]);foreach($q as $r)$GLOBALS['mininote_render_media'][$key][$type][(int)$r['entity_id']][]=$r;
        }
    }
}
function entity_media_rows(PDO $db,string $type,int $id): array {if(isset($GLOBALS['mininote_render_media'][spl_object_id($db)][$type][$id]))return $GLOBALS['mininote_render_media'][spl_object_id($db)][$type][$id];$q=$db->prepare('SELECT em.*,uf.original_name,uf.file_ext,uf.mime_type,uf.file_size,uf.visibility,uf.share_token,uf.stored_name FROM entity_media_links em JOIN user_files uf ON uf.id=em.file_id WHERE em.entity_type=? AND em.entity_id=? ORDER BY em.position,em.id');$q->execute([$type,$id]);return $q->fetchAll();}
function entity_media_kind(array $r): string {$mime=strtolower((string)($r['mime_type']??''));if(!safe_inline_mime($mime))return 'attachment';if(str_starts_with($mime,'image/'))return 'image';if(str_starts_with($mime,'audio/'))return 'audio';if(str_starts_with($mime,'video/'))return 'video';return 'attachment';}
function media_link_token(array $r): string {return (string)($r['access_token']??'');}
function media_signing_secret(): string {
    static $secret = null;
    if ($secret !== null) return $secret;
    global $config;
    $dir = rtrim((string)($config['data_path'] ?? ''), '/\\') . DIRECTORY_SEPARATOR . 'secrets';
    $file = $dir . DIRECTORY_SEPARATOR . 'media.key';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_link($file)) return $secret = '';

    try { $value = bin2hex(random_bytes(32)); }
    catch (Throwable $e) { return $secret = ''; }

    $fh = @fopen($file, 'c+');
    if (!is_resource($fh)) return $secret = '';
    if (is_link($file) || !@flock($fh, LOCK_EX)) {
        fclose($fh);
        return $secret = '';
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
        return $secret = $value;
    }
    // No writable private data path: owner-ticket support is disabled; session auth still works.
    return $secret='';
}
function media_owner_signature(string $token,int $uid,int $exp): string {
    $secret=media_signing_secret();if($secret==='')return '';
    return hash_hmac('sha256',$token.'|'.$uid.'|'.$exp,$secret);
}
function media_owner_ticket_valid(string $token,int $uid,int $exp,string $sig): bool {
    if($uid<=0||$exp<time()||$exp>time()+7200||$sig==='')return false;
    $expected=media_owner_signature($token,$uid,$exp);return $expected!==''&&hash_equals($expected,$sig);
}
function media_stream_url(array $r,bool $share=false,string $shareToken=''): string {
    $token=media_link_token($r);$u=app_base_url().'/media-file.php?token='.rawurlencode($token);
    if($share&&$shareToken!==''){$u.='&share='.rawurlencode($shareToken);return $u;}
    $user=current_user();if($user&&$token!==''){$uid=(int)$user['id'];$exp=time()+900;$sig=media_owner_signature($token,$uid,$exp);if($sig!=='')$u.='&owner='.$uid.'&exp='.$exp.'&sig='.rawurlencode($sig);}
    return $u;
}
function render_media_cards_admin(PDO $db,string $type,int $id): string {$rows=entity_media_rows($db,$type,$id);if(!$rows)return '';$count=count($rows);$cols=$count===2?2:($count===3?3:0);$h='<div class="entity-media-grid'.($cols?' media-cols-'.$cols:'').'">';foreach($rows as$r){$k=entity_media_kind($r);$src=media_stream_url($r).'&inline=1';$down=media_stream_url($r);$h.='<article class="entity-media-card media-kind-'.e($k).'"><div class="entity-media-preview">';if($k==='image')$h.='<button type="button" class="media-lightbox-trigger" data-lightbox-src="'.e($src).'" data-lightbox-alt="'.e($r['original_name']).'" aria-label="نمایش بزرگ تصویر"><img loading="lazy" decoding="async" src="'.e($src).'" alt="'.e($r['original_name']).'"></button>';elseif($k==='audio')$h.='<audio controls preload="metadata" src="'.e($src).'"></audio>';elseif($k==='video')$h.='<video controls preload="metadata" src="'.e($src).'"></video>';else $h.='<span class="file-icon large">'.e(managed_file_icon((string)$r['file_ext'])).'</span>';$h.='</div><div class="entity-media-meta"><b>'.e($r['original_name']).'</b><small>'.e(strtoupper((string)$r['file_ext'])).' · '.e(format_bytes((int)$r['file_size'])).'</small>'.(!empty($r['caption'])?'<p>'.e($r['caption']).'</p>':'').(!empty($r['transcript'])?'<details class="media-transcript"><summary>متن ویس</summary><p>'.nl2br(e($r['transcript'])).'</p></details>':'').'<div class="entity-media-actions"><a class="btn mini ghost" href="'.e($down).'">⇩ فایل</a><form method="post">'.csrf_field().'<input type="hidden" name="action" value="detach_entity_media"><input type="hidden" name="media_id" value="'.(int)$r['id'].'"><button class="btn mini danger">حذف پیوست</button></form></div></div></article>';}$h.='</div>';return $h;}
function render_entity_media_manager_eager(PDO $db,int $uid,string $type,int $id,string $title='رسانه و فایل‌ها'): string {if(!media_entity_owner($db,$type,$id,$uid))return '';$module=module_key_for_entity_type($type);if($module===null||!module_user_can($db,$uid,$module,'view'))return '';$files=[];static $fileCache=[];$fileKey=spl_object_id($db).':'.$uid;if(isset($fileCache[$fileKey]))$files=$fileCache[$fileKey];elseif(module_user_can($db,$uid,'files','view')){$q=$db->prepare('SELECT id,original_name FROM user_files WHERE user_id=? ORDER BY created_at DESC LIMIT 250');$q->execute([$uid]);$files=$fileCache[$fileKey]=$q->fetchAll();}$access='<label>دسترسی رسانه<select name="access_scope"><option value="inherit" selected>همراه با محتوا (پیشنهادی)</option><option value="private">فقط خصوصی</option><option value="share">فقط Share</option><option value="public">عمومی</option></select></label>';$h='<details class="entity-media-manager"><summary>◫ '.e($title).'</summary>'.render_media_cards_admin($db,$type,$id).'<div class="entity-media-add-grid"><form method="post" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="attach_entity_media"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$id.'"><label>انتخاب از فایل‌های من<select name="file_id" required><option value="">انتخاب فایل…</option>';foreach($files as$f)$h.='<option value="'.(int)$f['id'].'">'.e($f['original_name']).'</option>';$h.='</select></label><label>نمایش<select name="display_mode"><option value="auto">خودکار</option><option value="inline">داخل محتوا</option><option value="attachment">فقط پیوست</option></select></label>'.$access.'<label>کپشن<input name="caption"></label><button class="btn mini ghost">اتصال</button></form><form method="post" enctype="multipart/form-data" class="stack compact-stack">'.csrf_field().'<input type="hidden" name="action" value="upload_entity_media"><input type="hidden" name="entity_type" value="'.e($type).'"><input type="hidden" name="entity_id" value="'.$id.'"><label>آپلود جدید<input type="file" name="media_file" accept="image/*,audio/*,video/*,.pdf,.txt,.md,.zip,.rar,.7z,.docx,.xlsx,.pptx" required></label><label>نمایش<select name="display_mode"><option value="auto">خودکار</option><option value="inline">داخل محتوا</option><option value="attachment">فقط پیوست</option></select></label>'.$access.'<label>کپشن<input name="caption"></label><button class="btn mini primary">آپلود و اتصال</button></form><section class="voice-recorder" data-voice-recorder><div class="voice-recorder-head"><b>🎙 ضبط سریع ویس</b><small>شروع، صحبت، توقف و ذخیره؛ بدون رفتن به صفحه فایل‌ها.</small></div><div class="voice-recorder-controls"><button type="button" class="btn mini primary" data-voice-start>شروع ضبط</button><button type="button" class="btn mini danger" data-voice-stop disabled>توقف</button><span class="voice-recorder-time" data-voice-time>۰۰:۰۰</span></div><audio controls preload="metadata" data-voice-preview hidden></audio><label>عنوان / توضیح کوتاه<input type="text" data-voice-caption placeholder="مثلاً توضیح مرحله"></label><label>متن ویس <small class="muted">اختیاری</small><textarea name="transcript" rows="3" data-voice-transcript placeholder="می‌توانی متن را بنویسی یا در مرورگر پشتیبانی‌شده همزمان تبدیل گفتار به متن شود."></textarea></label><button type="button" class="btn mini ghost" data-voice-dictate>⌁ تبدیل گفتار به متن</button><button type="button" class="btn mini primary" data-voice-save disabled>ذخیره و اتصال ویس</button><p class="muted voice-recorder-status" data-voice-status></p></section></div></details>';return $h;}
function render_entity_media_public(PDO $db,string $type,int $id,bool $share=false,string $shareToken=''): string {$rows=entity_media_rows($db,$type,$id);$visible=[];foreach($rows as$r){$scope=(string)($r['access_scope']??'inherit');$ok=$scope==='public'||$scope==='inherit'||($share&&$scope==='share');if($scope==='private'||(!$share&&$scope==='share'))$ok=false;if($ok&&media_link_token($r)!=='')$visible[]=$r;}if(!$visible)return '';$count=count($visible);$cols=$count===2?2:($count===3?3:0);$h='<div class="public-entity-media'.($cols?' media-cols-'.$cols:'').'">';foreach($visible as$r){$k=entity_media_kind($r);$src=media_stream_url($r,$share,$shareToken).'&inline=1';$down=media_stream_url($r,$share,$shareToken);$h.='<article class="public-entity-media-item media-kind-'.e($k).'">';$inline=(string)$r['display_mode']!=='attachment'&&in_array($k,['image','audio','video'],true);if($inline&&$k==='image')$h.='<button type="button" class="media-lightbox-trigger" data-lightbox-src="'.e($src).'" data-lightbox-alt="'.e($r['original_name']).'" aria-label="نمایش بزرگ تصویر"><img loading="lazy" decoding="async" src="'.e($src).'" alt="'.e($r['original_name']).'"></button>';elseif($inline&&$k==='audio')$h.='<audio controls preload="metadata" src="'.e($src).'"></audio>';elseif($inline&&$k==='video')$h.='<video controls preload="metadata" src="'.e($src).'"></video>';$h.='<div><a href="'.e($down).'">📎 '.e($r['original_name']).'</a>'.(!empty($r['caption'])?'<p>'.e($r['caption']).'</p>':'').(!empty($r['transcript'])?'<details class="media-transcript"><summary>متن ویس</summary><p>'.nl2br(e($r['transcript'])).'</p></details>':'').'</div></article>';}$h.='</div>';return $h;}
function copy_entity_media_links(PDO $db,string $srcType,int $srcId,string $dstType,int $dstId): void {$q=$db->prepare('SELECT file_id,display_mode,caption,position,access_scope,transcript FROM entity_media_links WHERE entity_type=? AND entity_id=?');$q->execute([$srcType,$srcId]);$i=$db->prepare('INSERT OR IGNORE INTO entity_media_links(entity_type,entity_id,file_id,display_mode,caption,position,created_at,updated_at,access_scope,access_token,transcript) VALUES(?,?,?,?,?,?,?,?,?,?,?)');foreach($q as$r)$i->execute([$dstType,$dstId,(int)$r['file_id'],$r['display_mode'],$r['caption'],(int)$r['position'],now(),now(),$r['access_scope']??'inherit',bin2hex(random_bytes(24)),$r['transcript']??'']);}


// v1.2.35 — project stages can form an arbitrary-depth tree.
function project_stage_tree_rows(array $rows): array {
    $children=[];
    foreach($rows as $r){$pid=(int)($r['parent_stage_id']??0);$children[$pid][]=$r;}
    foreach($children as &$group)usort($group,fn($a,$b)=>((int)$a['position']<=>(int)$b['position']) ?: ((int)$a['id']<=>(int)$b['id']));unset($group);
    $out=[];$seen=[];
    $walk=function(int $pid,string $prefix,int $depth) use (&$walk,&$children,&$out,&$seen){
        if($depth>20)return;
        foreach($children[$pid]??[] as $i=>$r){$id=(int)$r['id'];if(isset($seen[$id]))continue;$seen[$id]=1;$num=$prefix===''?(string)($i+1):$prefix.'-'.($i+1);$r['_stage_number']=$num;$r['_stage_depth']=$depth;$out[]=$r;$walk($id,$num,$depth+1);}
    };
    $walk(0,'',0);
    // Orphans/cyclic leftovers stay visible rather than disappearing.
    foreach($rows as $r){$id=(int)$r['id'];if(!isset($seen[$id])){$r['_stage_number']=(string)(count($out)+1);$r['_stage_depth']=0;$out[]=$r;}}
    return $out;
}
function delete_scoped_tree_rows(PDO $db,string $kind,int $rootId,int $containerId): bool {
    $defs=[
      'checklist'=>['table'=>'checklist_items','container'=>'checklist_id','parent'=>'parent_item_id','media'=>'checklist_item'],
      'project'=>['table'=>'project_stages','container'=>'project_id','parent'=>'parent_stage_id','media'=>'project_stage'],
      'template'=>['table'=>'workflow_template_stages','container'=>'template_id','parent'=>'parent_stage_id','media'=>'template_stage'],
    ];
    if(!isset($defs[$kind])||$rootId<=0||$containerId<=0)return false;
    $d=$defs[$kind];$table=$d['table'];$container=$d['container'];$parent=$d['parent'];
    $exists=$db->prepare("SELECT 1 FROM $table WHERE id=? AND $container=?");$exists->execute([$rootId,$containerId]);if(!$exists->fetchColumn())return false;
    $cte="WITH RECURSIVE kids(id) AS (SELECT ? UNION SELECT t.id FROM $table t JOIN kids k ON t.$parent=k.id WHERE t.$container=?) ";
    // A malformed cross-container parent link must not let ON DELETE CASCADE remove somebody else's row.
    $detach=$db->prepare($cte."UPDATE $table SET $parent=NULL WHERE $container<>? AND $parent IN (SELECT id FROM kids)");$detach->execute([$rootId,$containerId,$containerId]);
    $media=$db->prepare($cte."DELETE FROM entity_media_links WHERE entity_type=? AND entity_id IN (SELECT id FROM kids)");$media->execute([$rootId,$containerId,$d['media']]);
    $delete=$db->prepare($cte."DELETE FROM $table WHERE $container=? AND id IN (SELECT id FROM kids)");$delete->execute([$rootId,$containerId,$containerId]);
    return true;
}


// v1.2.38 — a parent project stage completes automatically when all of its children/subitems complete.
function recalc_project_stage_completion(PDO $db,int $stageId,bool $bubble=true,int $expectedProjectId=0,array $visited=[]): void {
    if($stageId<=0||isset($visited[$stageId]))return;$visited[$stageId]=true;
    $q=$db->prepare('SELECT id,project_id,parent_stage_id,is_done FROM project_stages WHERE id=?');$q->execute([$stageId]);$st=$q->fetch();if(!$st)return;
    $projectId=(int)$st['project_id'];if($projectId<=0||($expectedProjectId>0&&$projectId!==$expectedProjectId))return;if($expectedProjectId<=0)$expectedProjectId=$projectId;
    $required=[];
    $q=$db->prepare('SELECT is_done FROM project_stages WHERE parent_stage_id=? AND project_id=? ORDER BY position,id');$q->execute([$stageId,$projectId]);foreach($q as$r)$required[]=(int)$r['is_done'];
    $q=$db->prepare("SELECT CASE WHEN i.sync_enabled=1 AND s.id IS NOT NULL THEN s.is_done ELSE i.is_done END d FROM project_stage_template_items i LEFT JOIN workflow_template_stages s ON s.id=i.template_stage_id WHERE i.stage_id=?");$q->execute([$stageId]);foreach($q as$r)$required[]=(int)$r['d'];
    $q=$db->prepare("SELECT CASE WHEN i.sync_enabled=1 AND c.id IS NOT NULL THEN c.is_done ELSE i.is_done END d FROM project_stage_checklist_items i LEFT JOIN checklist_items c ON c.id=i.checklist_item_id WHERE i.stage_id=?");$q->execute([$stageId]);foreach($q as$r)$required[]=(int)$r['d'];
    if($required){$done=!in_array(0,$required,true);$newDone=$done?1:0;if($newDone!==(int)$st['is_done'])$db->prepare('UPDATE project_stages SET is_done=?,completed_at=?,updated_at=? WHERE id=?')->execute([$newDone,$newDone?now():null,now(),$stageId]);}
    if(function_exists('favorites_complete_tasks'))favorites_complete_tasks($db,'project',$stageId);
    $parent=(int)($st['parent_stage_id']??0);if($bubble&&$parent>0)recalc_project_stage_completion($db,$parent,true,$expectedProjectId,$visited);
}
function recalc_template_parent_completion(PDO $db,int $stageId,int $expectedTemplateId=0,array $visited=[]): void {
    if($stageId<=0||isset($visited[$stageId]))return;$visited[$stageId]=true;
    $q=$db->prepare('SELECT template_id,parent_stage_id,is_done FROM workflow_template_stages WHERE id=?');$q->execute([$stageId]);$st=$q->fetch();if(!$st)return;
    $templateId=(int)$st['template_id'];if($templateId<=0||($expectedTemplateId>0&&$templateId!==$expectedTemplateId))return;if($expectedTemplateId<=0)$expectedTemplateId=$templateId;
    $c=$db->prepare('SELECT COUNT(*) total,SUM(CASE WHEN is_done=1 THEN 1 ELSE 0 END) done FROM workflow_template_stages WHERE parent_stage_id=? AND template_id=?');$c->execute([$stageId,$templateId]);$r=$c->fetch();
    if((int)$r['total']>0){$done=((int)$r['done']===(int)$r['total']);if(($done?1:0)!==(int)$st['is_done']){$db->prepare('UPDATE workflow_template_stages SET is_done=?,completed_at=? WHERE id=?')->execute([$done?1:0,$done?now():null,$stageId]);sync_template_stage_to_project_items($db,$stageId);}}
    $parent=(int)($st['parent_stage_id']??0);if($parent>0)recalc_template_parent_completion($db,$parent,$expectedTemplateId,$visited);
}
function render_stage_linked_notes_manager(PDO $db,int $uid,int $projectId,int $stageId,array $availableNotes): string {
    $q=$db->prepare('SELECT l.*,n.title,n.body,n.category,n.updated_at FROM project_stage_note_links l JOIN notes n ON n.id=l.note_id WHERE l.stage_id=? AND n.user_id=? AND n.is_archived=0 ORDER BY l.position,l.note_id');$q->execute([$stageId,$uid]);$rows=$q->fetchAll();
    $h='<details class="stage-note-manager"><summary>📝 یادداشت‌های مرحله'.($rows?' · '.fa_digits(count($rows)):'').'</summary><div class="stage-note-list">';
    foreach($rows as$r){$snippet=trim(strip_tags((string)$r['body']));if(text_len($snippet)>180)$snippet=text_substr($snippet,0,180).'…';$h.='<article class="stage-linked-note"><div><a href="'.url('note',['id'=>(int)$r['note_id']]).'"><b>'.e($r['title']).'</b></a>'.($snippet!==''?'<p>'.e($snippet).'</p>':'').'<small>'.e($r['category']).' · '.e(fa_date($r['updated_at'])).'</small></div><div class="stage-note-actions"><form method="post">'.csrf_field().'<input type="hidden" name="action" value="toggle_project_stage_note_public"><input type="hidden" name="stage_id" value="'.$stageId.'"><input type="hidden" name="note_id" value="'.(int)$r['note_id'].'"><button class="btn mini ghost">'.(!empty($r['show_public'])?'نمایش در Public/Share ✓':'خصوصی').'</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="unlink_note_from_project_stage"><input type="hidden" name="stage_id" value="'.$stageId.'"><input type="hidden" name="note_id" value="'.(int)$r['note_id'].'"><button class="btn mini danger">قطع ارتباط</button></form></div></article>';}
    if(!$rows)$h.='<div class="empty small">یادداشتی به این مرحله وصل نشده.</div>';
    $h.='</div><div class="stage-note-add-grid"><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="link_note_to_project_stage"><input type="hidden" name="project_id" value="'.$projectId.'"><input type="hidden" name="stage_id" value="'.$stageId.'"><select name="note_id" required><option value="">انتخاب یادداشت موجود…</option>';foreach($availableNotes as$n)$h.='<option value="'.(int)$n['id'].'">'.e($n['title']).'</option>';$h.='</select><label class="check-line"><input type="checkbox" name="show_public" value="1"> نمایش در Public/Share</label><button class="btn mini primary">اتصال یادداشت</button></form><form method="post" class="compact-form">'.csrf_field().'<input type="hidden" name="action" value="create_note_for_project_stage"><input type="hidden" name="project_id" value="'.$projectId.'"><input type="hidden" name="stage_id" value="'.$stageId.'"><input name="title" placeholder="عنوان یادداشت جدید" required><textarea name="body" rows="3" placeholder="متن یادداشت…"></textarea><label class="check-line"><input type="checkbox" name="show_public" value="1"> نمایش در Public/Share</label><button class="btn mini ghost">＋ ساخت و اتصال</button></form></div></details>';
    return $h;
}
function render_public_stage_notes(PDO $db,int $stageId): string {
    if(!module_public_enabled($db,'notes'))return '';
    $q=$db->prepare('SELECT n.title,n.body,n.updated_at FROM project_stage_note_links l JOIN project_stages ps ON ps.id=l.stage_id JOIN projects p ON p.id=ps.project_id JOIN notes n ON n.id=l.note_id AND n.user_id=p.user_id WHERE l.stage_id=? AND l.project_id=p.id AND l.show_public=1 AND n.is_archived=0 AND NOT EXISTS(SELECT 1 FROM public_listings pl WHERE pl.entity_type=\'note\' AND pl.entity_id=n.id AND pl.private_override=1) ORDER BY l.position,l.note_id');$q->execute([$stageId]);$rows=$q->fetchAll();if(!$rows)return '';$h='<div class="public-stage-notes">';foreach($rows as$r)$h.='<aside class="public-stage-note"><b>📝 '.e($r['title']).'</b><div class="public-stage-note-body">'.note_body_html((string)$r['body']).'</div><small>آخرین ویرایش '.e(fa_date($r['updated_at'])).'</small></aside>';return $h.'</div>';
}

// Escape literal searches with SQL ESCAPE '!'. Proxy helpers live in network.php.
function like_escape(string $s): string
{
    return str_replace(['!','%','_'],['!!','!%','!_'],$s);
}

function render_entity_media_manager(PDO $db,int $uid,string $type,int $id,string $title='رسانه و فایل‌ها'): string {
    $module=module_key_for_entity_type($type);if(!$module||!module_user_can($db,$uid,$module,'view'))return '';
    if(isset($_GET['media'])&&$_GET['media']==='expanded')return render_entity_media_manager_eager($db,$uid,$type,$id,$title);
    $back=url((string)($_GET['page']??'dashboard'),['id'=>(int)($_GET['id']??0),'media'=>'expanded']);
    return '<details class="entity-media-manager lazy-media" data-lazy-media data-media-type="'.e($type).'" data-media-id="'.$id.'"><summary>'.e($title).'</summary><div data-media-content><p class="muted">هنگام بازشدن بارگذاری می‌شود.</p><noscript><a href="'.e($back).'">بارگذاری رسانه‌های این صفحه</a></noscript></div></details>';
}

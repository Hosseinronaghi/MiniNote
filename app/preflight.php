<?php
function preflight_or_exit(array $config): void
{
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        http_response_code(500);
        $app = htmlspecialchars($config['app_name'] ?? 'دفتر من', ENT_QUOTES, 'UTF-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نیازمندی نصب — '.$app.'</title><style>@import url("https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800;900&display=swap");body{font-family:Vazirmatn,Tahoma,Arial,sans-serif;background:#f6f7f9;color:#17181b;margin:0;display:grid;place-items:center;min-height:100vh}.box{width:min(620px,calc(100% - 36px));background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:28px;box-sizing:border-box;box-shadow:0 16px 45px rgba(0,0,0,.06)}h1{font-size:22px;margin:0 0 12px}p{line-height:1.9;color:#606671}code{direction:ltr;display:inline-block;background:#f1f3f6;padding:3px 7px;border-radius:7px;color:#4f46e5}.ok{margin-top:18px;padding:12px;border-radius:10px;background:#f4f4ff}</style></head><body><main class="box"><h1>یک افزونه PHP باید فعال شود</h1><p>این برنامه برای دیتابیس سبک و بدون تنظیمات از <strong>SQLite</strong> استفاده می‌کند، اما افزونه <code>pdo_sqlite</code> روی این سرور فعال نیست.</p><p>در کنترل‌پنل هاست، PHP Extensions را باز کن و <code>pdo_sqlite</code> و <code>sqlite3</code> را فعال کن. در سرورهای Debian/Ubuntu نیز معمولاً نصب بسته SQLite مربوط به نسخه PHP کافی است.</p><div class="ok">بعد از فعال‌سازی، همین صفحه را Refresh کن؛ دیتابیس به‌صورت خودکار ساخته می‌شود.</div></main></body></html>';
        exit;
    }
}

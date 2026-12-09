# ممیزی کارایی MiniNote 1.5.1

> یادداشت 1.6.2: معماری سبک و Cacheهای Request-level حفظ شده‌اند. Rate Limitها Index دارند، Service Worker فقط Assetهای نسخه‌دار را Cache می‌کند و هیچ Migration/Sync سنگینی در Render عمومی اضافه نشده است. بااین‌حال `index.php`، `app/controllers/index_post.php` و CSS اصلی همچنان بزرگ‌اند؛ تفکیک آن‌ها باید همراه تست Regression و در نسخه بعدی انجام شود، نه با بازنویسی پرریسک در Patch امنیتی.

این نسخه عمداً قابلیت بزرگ جدید اضافه نمی‌کند و روی کاهش کار تکراری، جداسازی مسئولیت‌ها و سبک‌تر شدن مسیرهای پرتکرار تمرکز دارد.

## مشکلاتی که در 1.5.0 تأیید شد

1. `index.php` هم Rendererهای GET و هم حدود 100KB منطق POST را در یک فایل نگه می‌داشت؛ بنابراین حتی درخواست‌های عادی GET مجبور به Parse کردن کل کنترلر POST بودند.
2. صفحه تنظیمات همه بخش‌ها را هم‌زمان Render می‌کرد. در نتیجه باز کردن «تنظیمات» حتی وقتی فقط تغییر نام کاربری لازم بود، فهرست Backupها، Version History، Storage Health و Security Review را نیز محاسبه می‌کرد.
3. `module_row()` برای هر بررسی ماژول یک Query مستقل اجرا می‌کرد. منو، Search و Public visibility می‌توانستند همان جدول کوچک را چند بار در یک Request بخوانند.
4. `user_is_admin()` با وجود اینکه `require_auth()` وضعیت حساب را همان Request تازه‌سازی کرده بود، دوباره جدول `users` را Query می‌کرد.
5. Registry بخش‌های سفارشی برای Navigation در یک Request قابل Cache شدن بود ولی هر بار Query می‌شد.
6. CSS و JavaScript در طول نسخه‌های متعدد بزرگ شده‌اند. اندازه فعلی هنوز بحرانی نیست، اما تعدادی Selector/Media Query تکراری وجود دارد. حذف کورکورانه آن‌ها ریسک Regression ظاهری دارد و در این Release انجام نشده است.

## اصلاحات 1.5.1

- منطق POST اصلی از `index.php` به `app/controllers/index_post.php` منتقل شد و فقط برای Requestهای POST Load می‌شود.
- Renderer تنظیمات به `app/settings.php` منتقل شد و فقط هنگام ورود به صفحه تنظیمات Load می‌شود.
- تنظیمات به تب‌های «حساب»، «ظاهر»، «بخش‌ها»، «داده و پشتیبان»، «امنیت و سیستم» تقسیم شد.
- Queryهای Backup/Version History فقط در تب «داده و پشتیبان» اجرا می‌شوند.
- Security/System checks فقط در تب «امنیت و سیستم» اجرا می‌شوند.
- Module Registry یک Cache در سطح همان Request دارد و `module_row()` از آن استفاده می‌کند.
- Navigation بخش‌های سفارشی نیز در سطح Request Cache می‌شود.
- `user_is_admin()` برای کاربر فعلی از Session تازه‌شده توسط `require_auth()` استفاده می‌کند و Query تکراری نمی‌زند.
- رفتار Performance نسخه 1.4.2 حفظ شده: Migration فقط با تغییر `schema_version`، عدم Full Sync هنگام Render، Toggleهای سبک و Service Worker بدون دخالت در صفحات خصوصی.

## مواردی که عمداً در این Release حذف/ادغام نشد

- CSS قدیمی به‌صورت خودکار Purge نشد؛ چون بسیاری از کلاس‌ها Runtime-generated هستند و Purge خودکار می‌تواند UI را بشکند.
- Full Reconcile قالب/چک‌لیست برای عملیات ساختاری Add/Delete/Reorder حفظ شده است. برای Toggle و تغییرات ساده مسیر Incremental باقی مانده.
- SQLite به موتور دیگری مهاجرت نکرد؛ برای Workspace شخصی/چندکاربر محدود، WAL + Indexهای فعلی همچنان انتخاب مناسب و سبک است.

## پیشنهاد تست پس از ارتقا

- Dashboard، Project بزرگ، Checklist درختی و Template درختی را روی موبایل و دسکتاپ باز کن.
- چند Toggle پیاپی بزن و زمان واکنش را با 1.5.0 مقایسه کن.
- تب‌های تنظیمات را جدا باز کن و مطمئن شو Backup/Version History فقط در تب داده ظاهر می‌شوند.
- در PWA یک Hard Refresh انجام بده تا Assetهای 1.5.1 دریافت شوند.

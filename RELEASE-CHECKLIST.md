# Release checklist — 1.9.0

## خودکار

- [ ] اجرای `tools/release-check.sh` با PHP 8+، Node.js و `rg`
- [ ] تطابق `VERSION`، `update-manifest.json` و Schema هدف
- [ ] PHP lint، JavaScript syntax، JSON parse و تست‌های امنیتی سبز
- [ ] نبود SQLite، Backup، Upload، Log، Secret، `.env` واقعی یا فایل Runtime در ZIP
- [ ] نبود `upload-api.php` و `assets/app.css` قدیمی در بسته جدید
- [ ] `zipinfo -t` و کنترل نبود مسیر absolute/`..`/Symlink در ZIP نهایی

## Upgrade و داده

- [ ] تست روی کپی نصب 1.6.0 و 1.6.1 با `config.php` قدیمی
- [ ] کنترل Migration خودکار `files-storage` و `plugins` به فضای خصوصی
- [ ] کنترل Schema `163` و خروج یک‌باره نشست‌های قدیمی
- [ ] ساخت، دانلود، استخراج و Restore دستی یک Backup آزمایشی
- [ ] شبیه‌سازی Update ناموفق و کنترل Rollback و حذف فایل تازه
- [ ] تست Trash/Restore پروژه دارای فایل، Comment و Dependency

## امنیت و سطح دسترسی

- [ ] ورود ناموفق/Rate Limit، تغییر رمز و ابطال نشست دیگر
- [ ] کاربر عادی نتواند Backup سراسری، Update، Plugin یا مدیریت کاربران را ببیند/اجرا کند
- [ ] Share رمزدار روی HTML، Media، Feedback و Comment همان رمز/انقضا را اعمال کند
- [ ] تغییر رمز Share، نشست Unlock قبلی را باطل کند
- [ ] محتوای Archived و Slug خصوصی از Public قابل دسترسی نباشد
- [ ] HTML/SVG/PDF آپلودشده inline اجرا نشود
- [ ] تست XSS یادداشت با `onclick`، `style`، `javascript:` و `href` بدون Quote
- [ ] تست SSRF با IP خصوصی، Redirect خصوصی و DNS نامعتبر

## مرورگر و UX

- [ ] پروژه/قالب/چک‌لیست تو‌در‌تو، Sync، Reorder و Dependency روی Desktop
- [ ] Upload قطعه‌ای، تصویر، Audio/Video range و Voice روی Android/iOS هدف
- [ ] Refresh PWA، Offline fallback و Share Target
- [ ] بررسی RTL، حالت تیره و پنج Palette بدون Regression بصری

## انتشار عمومی

- [ ] مرور دستی `git diff` و Secret Scan
- [ ] تکمیل Security contact/Private Vulnerability Reporting
- [ ] انتخاب مجوز و افزودن `LICENSE`
- [ ] Tag، نام ZIP و Release Notes همگی `1.6.5`

راهنمای قابلیت‌های جدید، Cron، TMDB و کلید امضا: `RELEASE-1.8.0-FA.md`. کلید خصوصی را روی هاست نصب نکن.

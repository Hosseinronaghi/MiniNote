# وضعیت و نقشه راه MiniNote — پس از 1.6.2

## تکمیل‌شده

- [x] پروژه و مرحله چندسطحی، وزن پیشرفت و وابستگی بدون چرخه
- [x] قالب/چک‌لیست تو‌در‌تو با Sync و Snapshot مستقل
- [x] یادداشت Rich Text محدود، Backlink و رسانه/ویس مشترک
- [x] Inbox، تقویم، Activity، Command Palette و Share Target
- [x] مدیریت چندکاربره، نقش‌ها، Module Registry و بخش سفارشی
- [x] Public Listing، Share رمزدار/منقضی‌شونده و Feedback
- [x] Trash/Restore تراکنشی، Version History و Bulk Actions
- [x] Backup، Updater، Rollback، Plugin Manager و CLI نگهداری
- [x] فضای خصوصی خارج Web Root، لاگ امن و Rate Limit پایدار
- [x] PWA بدون Cache داده خصوصی و بسته پاک برای انتشار

## اولویت‌های پیشنهادی 1.7

- [ ] شکستن `index.php` و کنترلر POST به سرویس/Rendererهای دامنه‌ای کوچک‌تر، همراه با تست واحد
- [ ] مجموعه تست یکپارچه با SQLite موقت برای مالکیت چندکاربره، Public/Share و Trash/Restore
- [ ] تست مرورگر خودکار برای موبایل، ضبط صوت، Upload قطعه‌ای و PWA
- [ ] صف Job/Cron با Lock برای Link Health، پاک‌سازی Chunk و Backup دوره‌ای
- [ ] سیاست نگهداری Backup/Log و نمایش مصرف Disk در پنل مدیر
- [ ] خودمیزبانی Vazirmatn برای حذف درخواست شخص ثالث و تکمیل آفلاین
- [ ] آیکن‌های PNG با اندازه‌های استاندارد برای سازگاری نصب PWA در مرورگرهای بیشتر
- [ ] امضای رمزنگاری‌شده Release/Plugin یا Allow-list ناشر، علاوه بر بررسی ساختار ZIP
- [ ] Export/Import کاربرمحور برای جابه‌جایی داده بدون Backup سراسری

## پیش از اعلام Stable عمومی

- [ ] تست Upgrade با کپی ناشناس‌شده از دیتابیس‌های 1.4، 1.5 و 1.6
- [ ] تست واقعی Apache و Nginx، PHP 8.0/8.2/8.4 و Android/iOS
- [ ] تست بازیابی کامل Backup روی یک نصب خالی
- [ ] انتخاب مجوز و افزودن فایل واقعی `LICENSE`
- [ ] فعال‌کردن Private Vulnerability Reporting و CI اجباری برای Release

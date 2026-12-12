## 2.0.4

- Inline HTML documents inherit the site font and use the full article layout.
- Choose public destinations from note and media editors; attach media when saving.

## 2.0.3

- Preview and import HTML or ZIP into notes, with isolated original layout and an editable text mode.
- Local CSS, image and font support for portable ZIP folders, with note publication permissions.

## 2.0.0

- Studio visual system and shorter public URLs for existing publications.
- Publication management and copy-link controls.

## 1.9.0

- Independent audio/video library and note attachments, access-controlled publications and friendly URLs.
- Shared Range streaming, same-page bulk trash, backup capacity checks and public pagination.

# 1.8.0

- Favorites trash/history/collections, duplicate identifiers and revision-protected bulk changes.
- Book progress/dates and TV season/episode progress with undo and next-episode action.
- Atomic JSON library/bookmark exchange, replay safety and connected task graphs.
- AJAX task creation, bounded idempotency, project filters/fold-all and media lazy loading.
- Backup scheduling/retention locks, diagnostics, Ed25519 update signatures and release CI.
- Schema 180 and new integration/browser/recovery/signature coverage.

# 1.7.0

- Private favorites/library with movie, TV, book and extensible interest kinds, filters, covers, notes and ratings.
- TMDB search/detail preview by title or IMDb/TMDB reference; optional server read token.
- Atomic bulk links to checklists/project stages and optional one-time completion status; existing bookmarks preserved.
- Stable project toggles, partial weighted progress, inline title editing and persistent collapsed stages.
- Cleaner navigation, progressive project forms, mobile bottom bar and menu dismissal.
- Schema 170; new integration/browser tests and release guide.

# Changelog

## 1.6.8 — Restore recovery and regression fixes

- Restore compatible schema 163/164 backups in the existing SQLite database transaction with a commit token and persistent filesystem recovery journal. Respect custom paths, invalidate sessions and create a safety backup.
- Coordinate app requests and maintenance through shared/exclusive file locks.
- Add complete backup v3 hashes and enforce complete update payload hash coverage; hashes do not authenticate a publisher.
- Fix LIKE SQL, public CSP boot scripts, inline confirmations, proxy allowlists, toggle response ordering and reminder fields.
- Refresh release tests, cache version and deployment documentation. See RELEASE-1.6.8-FA.md for limits.

## 1.6.7 — Backup restore, update integrity, maintenance

- Added a real restore-from-backup path: backups now carry a `backup-manifest.json` (`app`, `version`, `schema_version`, `db_file`), and a new restore routine validates the manifest, refuses newer schema versions, integrity-checks the database and swaps data directories atomically with rollback. Schema 163 backups without the manifest are rejected.
- Hardened the three project-stage actions (apply template/checklist to stage, add stage) and related toggles into single transactions so interrupted writes can no longer leave half-applied data.
- Update packages are hash-verified before any file is copied: per-file SHA-256 from a new optional `files` map in `update-manifest.json`, plus an optional pinned whole-package hash via `update_expected_sha256`. Full signature verification remains on the roadmap.
- Client IP is now centralized (`mininote_client_ip()`) so rate limiting works correctly behind a trusted TLS-terminating proxy with `trust_proxy_headers`; raw `REMOTE_ADDR` reads in auth and public feedback were replaced.
- Inline scripts now run under a per-request CSP nonce instead of `unsafe-inline` in `script-src`.
- Capped entity version history at the newest 50 snapshots per entity; added pruning for `activity_log` (>90 days) and `security_attempts` (>7 days).
- New schema 164 indexes: `(user_id, is_archived, updated_at DESC)` on projects and checklists, `(user_id, updated_at DESC)` on workflow_templates, and `(tag_id, link_id)` on link_tag_map.
- `maintenance-cli.php` gained a `maintain` job (also part of `all`): temp/deleted cleanup, table pruning and backup retention (newest 10).
- share-target.php now fails closed on empty Origin or empty/unexpected Sec-Fetch-Site headers.
- Known limitation: timestamps are still stored in the configured local timezone, not UTC; changing the timezone later would reinterpret historical timestamps. A UTC migration is deferred.

## 1.6.6 — Inline checklist editing and workflow review

- Edit checklist titles in place with save/cancel, optional details, mobile and no-JavaScript support. Preserve input on save errors and reject stale revisions.
- Share atomic, validated checklist add/edit handlers between normal POST and AJAX; preserve project mirror synchronization.
- Fix PDO transaction tracking for setup, user administration, Inbox conversion, trash and stage/item subtree deletion.
- Reject snapshot ID collisions and roll back restore instead of replacing unrelated rows.
- Update checklist progress, ancestor status and completion dates after toggles; reload canonical tree after reordering.
- Allow undoing project completion when dependencies are incomplete, and keep project toggles atomic.
- Add workflow integration coverage for ownership, conflicts, rollback, writer locks and trash restore. Schema remains 163.

## 1.6.5 — Backup snapshot fix

- Fixed pre-update backup failure caused by mixing a raw SQLite transaction with PDO::commit().
- Build the SQLite snapshot on a separate connection; use SQLite3 online backup when VACUUM INTO fails. Never copy a live WAL database file directly.
- Preserve both underlying errors when neither SQLite snapshot method works.
- Added a WAL snapshot integration check.

## 1.6.4 — Checklist import transaction fix

- Fixed a PDO transaction mismatch that caused every checklist text import in 1.6.3 to fail after inserting rows.
- Added an executable SQLite integration test for hierarchy, completion, rollback and ownership.

## 1.6.3 — Checklist text import

- Added UTF-8 `.txt` upload or pasted text import to existing checklists. One line is one item, two leading spaces make a child, and `[x]` marks a completed item.
- Imports append up to 500 items per request in one transaction with owner/role checks, size and encoding limits, version snapshot, and project application sync.
- No database migration is required; schema remains 163.

## 1.6.2 — Security, data integrity & release hardening

- Closed stored-XSS paths in rich-note links, including unquoted `href` and event/style attributes.
- Enforced share passwords and expiry on media, feedback and stage-comment routes; password changes now invalidate previous share unlocks.
- Rejected malformed share-expiry dates instead of silently turning them into non-expiring links.
- Replaced the 3,000-row public-media authorization scan with a direct, cached publication check so older public items remain reachable.
- Prevented private share tokens from being bypassed through friendly public slugs.
- Applied active-owner and archive checks to predictable auto-slug lookups as well as public listings.
- Served SVG, HTML, PDF and other active/ambiguous formats as sandboxed downloads instead of same-origin inline content.
- Confined every database-backed stored filename to the managed upload root and prevented public caching of non-public media responses.
- Added a baseline Content Security Policy for application/public pages and stricter sandbox policy for downloads.
- Moved manual public files and installed plugins out of the web root, with verified migration from legacy directories.
- Added persistent rate limits for login, share unlock and public metadata fetches; logs now hash IP addresses and redact URL secrets.
- Added strict session handling and session revocation after password changes or administrator resets.
- Marked dynamic responses containing session-specific CSRF state as non-cacheable by default.
- Fixed global-backup authorization, atomic/verified backup creation, orphan file cleanup and all-or-nothing Trash restore.
- Made creation of a Trash snapshot and deletion of its live entity one atomic SQLite transaction.
- Added complete project Trash snapshots for dependencies/comments and permanent purge cleanup for public/share/media/version records.
- Rejected cyclic stage dependencies and automatically reopened stages whose new dependency is unfinished.
- Hardened update/plugin ZIP processing against traversal, symlinks, duplicates, oversized entries, partial replacement and broken plugin bootstraps.
- Made updater rollback/config behavior compatible with older local `config.php` files and validated package `VERSION` against its manifest.
- Ensured the updater installs the package's validated `update-manifest.json` instead of leaving stale release metadata behind.
- Fixed quick-voice CSRF naming, custom-section member permissions, archived-content publication and unsafe Host/proxy URL detection.
- Kept media-upload flash results intact by preventing background Fetch from consuming the POST redirect page.
- Validated Esfand day 30 against the actual Jalali leap year instead of accepting it every year.
- Enforced module/role permissions across navigation, dashboard, search, calendar, activity, bulk/trash, contextual downloads and cross-module selectors.
- Stopped client-controlled Host headers from influencing generated absolute URLs; first-admin setup now requires a throttled one-time token.
- Added owner-checked note-media and Inbox downloads so contextual attachments no longer need direct storage/public URLs.
- Rejected drag/drop reorder payloads that mix different owners, containers or parent branches.
- Made Inbox-to-note conversion idempotent/transactional and retained an Inbox voice file as note media.
- Made user/role changes atomic, rechecked the last active administrator under a write lock and revoked sessions on activation changes.
- Sandboxed third-party project preview frames and suppressed their referrer.
- Rejected symlink/special-file databases and overlapping private storage roots that could expose data or recurse into backups.
- Kept internal file/entity/user relation identifiers out of public custom-section output.
- Scoped session cookies to the application path and honored a trusted canonical HTTPS base URL when setting Secure cookies.
- Rejected cross-origin and same-site cross-origin PWA share-target submissions using Fetch Metadata plus Origin validation.
- Made manual rollback remove paths recorded as newly created by the selected update.
- Removed PHP 8.1-only `never` return declarations so the documented PHP 8.0 minimum is genuine.
- Made private HMAC/media-key creation lock-protected so concurrent first requests cannot cache different secrets.
- Made chunk offset validation and append one locked operation, preventing duplicate bytes during simultaneous retries.
- Made checklist/project/template tree traversal and deletion atomic/cycle-safe, removed descendant media links, fixed orphaned template children, and confined operations to the original container.
- Validated custom-section relation/select/date fields on the server, prevented cross-user relation IDs, and rendered authorized relation labels instead of raw IDs.
- Removed obsolete duplicate upload/CSS entry points and refreshed PWA cache, install, upgrade, security and release documentation.

## 1.6.1 — Calendar & Diagnostics Fix

- Fixed Calendar fatal error caused by querying the nonexistent `projects.target_date`; Calendar now uses the existing `projects.due_date`.
- Added private JSONL runtime/error logging with Request IDs and stack traces.
- Added admin-only Settings → «لاگ‌ها و خطاها» with application errors and user activity logs.
- Added safe clearing of MiniNote error-log files from the admin panel.

## 1.5.1 — Performance Audit & Settings Refactor

- تنظیمات به تب‌های مستقل تقسیم شد و محتوای سنگین فقط هنگام بازکردن همان تب Query/Render می‌شود.
- Module Registry در هر Request Cache می‌شود تا بررسی‌های تکراری فعال/عمومی/Search برای هر ماژول Query جدا اجرا نکنند.
- Navigation بخش‌های سفارشی نیز در همان Request Cache می‌شود.
- Renderer تنظیمات از index.php خارج و به app/settings.php منتقل شد تا فایل اصلی کوچک‌تر و مسئولیت‌ها جدا شوند.
- رفتار Performance/PWA نسخه 1.4.2 حفظ شده: Migration فقط بر اساس schema_version، عدم Sync هنگام Render و عدم رهگیری صفحات خصوصی توسط Service Worker.
- ظاهر و داده‌های موجود تغییر ساختاری ندارند و Migration دیتابیس جدیدی لازم نیست.

## 1.4.1

- Renamed the admin navigation section from «مراحل / قالب‌ها» to «ابزارها و قالب‌ها».
- Added safe multi-user administration with admin/user roles, activation control, username/display-name editing and password resets.
- Fresh installations create the first account as administrator; existing installations automatically promote the oldest account if no administrator exists.
- Added a single Users page for adding accounts after installation, suitable for the GitHub/public distribution.
- Login now rejects inactive accounts.
- Preserved per-user data isolation through existing user_id ownership checks.


## 1.4.0 — Professional / Stable / GitHub-ready

### Data safety
- Added server-side ZIP backups containing SQLite + private project uploads.
- Added authenticated backup download/delete controls in Settings.
- Added entity version snapshots for notes, projects, checklists, templates and links before edits.
- Added safe version restore for entity fields while creating a snapshot of the current state first.

### Project management
- Added stage dependency relationships.
- A stage with unfinished dependencies cannot be marked complete.
- Dependency management is available inside each project.
- Existing recursive project/template/checklist progress and live sync remain intact.

### Security and diagnostics
- Added a dedicated Security Review block.
- Added HSTS on HTTPS and Cross-Origin-Opener-Policy.
- Corrected Permissions Policy so same-origin microphone recording can work while camera/geolocation stay disabled.
- Kept private runtime data outside the web root.

### PWA
- Added `manifest.webmanifest`, service worker and application icon.
- Static shell assets are cached; sensitive download/media/backup endpoints are excluded from service-worker caching.

### GitHub readiness
- Added `SECURITY.md`, `UPGRADE.md`, `.env.example` and license-selection notice.
- Updated GitHub publication checklist.
- Release package contains no real database or private runtime data.

### Additional 1.4.0 completion items
- Added Trash/Restore snapshots for core top-level entities; project private files are retained while an item is recoverable.
- Added bulk archive/trash manager.
- Added weighted project progress (`weight` per project stage).
- Added recursive-safe retry restore for parent/child rows.

## 1.5.0 — Modules & Custom Sections
- Added Settings → Module Management for administrators.
- Built-in sections can be enabled/disabled without deleting their data.
- Module title, icon, menu visibility, public visibility, search participation, admin-only access and menu order are configurable.
- Sidebar is generated from the module registry instead of a fixed hard-coded list.
- Disabled modules are blocked server-side, not merely hidden in the UI.
- Added no-code Custom Sections with configurable text, long-text, URL, date, number, checkbox and select fields.
- Custom sections can be added to the sidebar, restricted to administrators, reordered, disabled and edited later.
- Custom-section records remain user-owned in multi-user installations.

## 1.6.0 — Workspace completion & administration

- Added **Settings → Update** with safe ZIP updates, update manifests, pre-update data backup, code rollback snapshots, update lock, protected paths and update history.
- Added optional GitHub Release checking/direct installation for public repositories.
- Added Plugin Manager with safe ZIP path validation and disabled-by-default installation.
- Added module-level Role/Permission matrix for view/create/edit/delete/publish.
- Added Inbox, Calendar and Activity views plus a Ctrl/Cmd+K command palette.
- Added PWA Share Target so shared text/URLs can land in Inbox.
- Added password protection for share links and note backlinks.
- Expanded Custom Sections with file/project/note/checklist/user relation field types.
- Added browser-assisted voice transcription where SpeechRecognition is supported.
- Made voice capture easier with a global quick-record button; it can attach directly to the current project, template, checklist or note, or save to Inbox.
- Added project- and template-level media/voice managers in addition to stage/item media.
- Added CLI maintenance commands for backup and stale-link health checks, suitable for cron.
- Preserved private runtime data outside public source packages and added GitHub-ready update packaging metadata.

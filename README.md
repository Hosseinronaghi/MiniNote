# MiniNote PHP Workspace

MiniNote is a lightweight self-hosted personal workspace built with PHP, SQLite and vanilla JavaScript. It combines projects, recursive stages, workflow templates, checklists, notes, bookmarks, files, reminders, public/share pages and media/voice attachments without requiring a heavy framework or build pipeline.

## MiniNote 2.1.0

[Download signed ZIP · دریافت نسخهٔ امضاشده](https://raw.githubusercontent.com/Hosseinronaghi/MiniNote/main/releases/mininote-php-workspace-v2.1.0.zip) · [SHA-256](releases/mininote-php-workspace-v2.1.0.zip.sha256) · [نصب](INSTALL-FA.md) · [ارتقا](UPGRADE.md)

در صفحهٔ «امروز» ایده‌ها را سریع ثبت کنید، کارهای عقب‌افتاده را جدا ببینید و پیشرفت پروژه‌ها را پیگیری کنید.

[![MiniNote — نمای امروز با داده‌های نمونه](releases/MiniNote-Today.png)](releases/MiniNote-Today.png)

Quick capture, separate overdue and daily reminders, progress tracking, expanded search and conflict detection in the note editor. [Release report in Persian](releases/MiniNote-2.1.0-Audit-FA.md).

Use the signed ZIP above for installation or in-app updates. Back up data and uploads first. Upgrade tested from 2.0.4. The repository README includes the preview and download links; the downloadable ZIP retains its original signed documentation.

## 1.9.0

See `RELEASE-1.9.0-FA.md` for media, public URLs and the signed upgrade from 1.8.0.

## 1.8.0 highlights

- Recoverable favorites trash, 50-version history, collections, duplicate-source checks and atomic bulk changes.
- Book page progress and dates; TV seasons, watched episodes, next episode and optional TMDB season suggestions.
- JSON library exchange with collections/history/progress, bookmarks and connected task ancestry; existing records are preserved.
- AJAX task/manual-stage creation with idempotent retries, project filters, fold-all and lazy media panels.
- Scheduled backup CLI with retention and locks; host diagnostics; signed Ed25519 updates and a CI workflow.
- Schema 180. Read `RELEASE-1.8.0-FA.md` before upgrading; live TMDB and Cron require configuration on your host.

## 1.7.0 highlights

- Private favorites: movies, TV, books and other interests; status/genre/year/tag/rating filters, cover and compact list views.
- TMDB suggestions by title or IMDb/TMDB URL, explicit field preview, protected personal notes and ratings; optional server token required.
- Single/bulk connections from favorites and existing bookmarks to checklists or project stages, with optional one-time completion status.
- Project toggles without reload, partial weighted progress, in-row titles, persistent collapsible stages and mobile bottom navigation.
- Schema 170; tested ZIP upgrades from 1.6.6, 1.6.7 and 1.6.8. See `RELEASE-1.7.0-FA.md` for setup and validation limits.

## 1.6.8 highlights

- Correct literal searches, CSP-compatible confirmations, trusted proxy allowlists and queued checklist toggles.
- Transactional row restore with persistent file recovery, exclusive maintenance locking, safety backup and legacy backup support.
- Complete backup/update file hashes were added in 1.6.8; publisher signature verification is added in 1.8.0. Historical details: `RELEASE-1.6.8-FA.md`.

- Edit checklist titles directly in their row, with save/cancel, optional details and conflict protection.
- Fixed tracked transactions in setup, user administration, Inbox conversion and subtree deletion; restores now reject colliding IDs instead of overwriting rows.
- Checklist toggles update parent status, progress and dates together; project dependency checks permit undoing completion.
- Existing checklists accept a UTF-8 `.txt` file or pasted text: one item per line, two spaces per child level, `[x]` for completed items. Limit: 500 items or 256 KiB per import.
- The 1.6.2 security and data integrity improvements remain included.

- Recursive project stages, templates and checklists.
- Live template/checklist sync with opt-out snapshots.
- Images, audio, video and files through a central file system.
- Voice recording from supported browsers.
- Project stage dependencies and automatic progress behavior.
- Version history snapshots for core editable entities.
- Secure SQLite/private-file backups.
- Public and token-share views with access controls.
- PWA manifest/service worker for installable shell behavior.
- System Health + Security Review.
- Multi-user administration with admin/user roles and an in-app account creation page.
- Password-protected, expiring share links whose media and feedback routes enforce the same access decision.
- Persistent login/share throttling, revocable sessions and privacy-preserving diagnostic logs.
- Atomic verified backups plus hardened ZIP updater/plugin installation and automatic rollback.
- Private runtime locations for database, uploads, manual public files, plugins, logs and backups.
- GitHub-ready repository hygiene and deployment documentation.

## Requirements

- PHP 8.0+
- PDO SQLite
- Recommended: cURL and ZipArchive
- Apache-compatible rewrite support when clean routes are desired
- HTTPS for production

## Quick start

1. Copy the application files to your web application directory.
2. Configure `MININOTE_DATA_PATH` to a writable path **outside** the public web root. Optional per-directory overrides are listed in `.env.example`.
3. For a fresh installation, set a random one-time `MININOTE_SETUP_TOKEN` of at least 32 characters.
4. Open the site, supply that token and create the first administrator account; remove the token afterward.
5. Open Settings and confirm System Health / Security Review.

Example environment values are provided in `.env.example`; they are examples only and are not loaded automatically by PHP.

## Runtime data

Do not commit runtime data. The SQLite database, uploads, manual public files, installed plugins, backups, logs, secrets and upload chunks belong outside the repository and outside the web root.

## Upgrade

See `UPGRADE.md` and `INSTALL-FA.md` before replacing files on an existing installation.

## Security

See `SECURITY.md`. Public/share content is opt-in; private files must remain outside the web root.

## License

This package does not choose an open-source license on behalf of the project owner. See `LICENSE-NOTICE.md` before publishing publicly.

## Modular workspace (v1.5.0)
Administrators can open **Settings → Module Management** to enable/disable built-in sections, rename them, change icons/order, limit a section to administrators, decide whether it participates in global search, and control whether its public surface is available. Disabling a built-in module does not delete its data.

MiniNote also supports **no-code custom sections**. An administrator can create a section and define text, long-text, URL, date, number, checkbox and select fields. Records remain separated by user in multi-user installations, while individual records can optionally be published when the section itself allows public output.

## Performance notes (v1.5.1)

The main POST controller and settings renderer are now loaded on demand. Settings are tabbed, and module/admin lookups use request-scoped caches to reduce repeated SQLite queries. See `PERFORMANCE-AUDIT-FA.md` for the detailed audit.

## Administration in 1.6

MiniNote includes an admin-only updater, module/role permissions, a plugin manager, Inbox, Calendar, Activity history and a command palette. The updater accepts only MiniNote packages containing `update-manifest.json`, creates a data backup and code rollback snapshot first, and protects runtime configuration/private-storage paths from replacement.

### Quick voice

Use the microphone button from anywhere in the authenticated workspace. On a project, template, checklist or note page, a recording can be attached directly to that item; otherwise it can be sent to Inbox. Supported browsers may also provide live speech-to-text through the browser SpeechRecognition API. Transcription support is browser-dependent and is not a server-side AI transcription service.

### Scheduled maintenance

For hosts with cron access:

```bash
php maintenance-cli.php backup
php maintenance-cli.php links
php maintenance-cli.php all
```

The CLI endpoint refuses web requests.

### Plugins

Plugins are installed from the admin panel as ZIP packages containing root `plugin.json` and `bootstrap.php`. New plugins are installed disabled and a plugin that throws during bootstrap is disabled automatically. Plugins execute trusted PHP code, so only install packages you have reviewed.

## Verification

Run `tools/release-check.sh` on a machine with PHP 8+, Node.js and `rg`. The script lints PHP/JavaScript, validates JSON, runs security regressions and checks for forbidden runtime artifacts.

The code audit and remaining operational recommendations are documented in `AUDIT-1.6.2-FA.md`.

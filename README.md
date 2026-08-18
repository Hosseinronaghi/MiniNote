# MiniNote PHP Workspace

MiniNote is a lightweight self-hosted personal workspace built with PHP, SQLite and vanilla JavaScript. It combines projects, recursive stages, workflow templates, checklists, notes, bookmarks, files, reminders, public/share pages and media/voice attachments without requiring a heavy framework or build pipeline.

## 1.4.0 highlights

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
- GitHub-ready repository hygiene and deployment documentation.

## Requirements

- PHP 8.0+
- PDO SQLite
- Recommended: cURL and ZipArchive
- Apache-compatible rewrite support when clean routes are desired
- HTTPS for production

## Quick start

1. Copy the application files to your web application directory.
2. Configure `MININOTE_DATA_PATH` to a writable path **outside** the public web root.
3. Open the site and create the first account.
4. Open Settings and confirm System Health / Security Review.

Example environment values are provided in `.env.example`; they are examples only and are not loaded automatically by PHP.

## Runtime data

Do not commit runtime data. The SQLite database, private uploads, backups, logs and upload chunks belong outside the repository and outside the web root.

## Upgrade

See `UPGRADE.md` and `INSTALL-FA.md` before replacing files on an existing installation.

## Security

See `SECURITY.md`. Public/share content is opt-in; private files must remain outside the web root.

## License

This package does not choose an open-source license on behalf of the project owner. See `LICENSE-NOTICE.md` before publishing publicly.

# Changelog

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

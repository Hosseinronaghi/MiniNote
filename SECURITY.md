# Security Policy

MiniNote is a self-hosted personal/small-team workspace. Everything is private by default; public listings, direct file links and token shares are explicit publication surfaces.

## Supported release

Security fixes in this package target `1.8.0`. Older copies should be upgraded before being exposed to the Internet.

## Deployment requirements

- Run PHP 8.0+ with PDO SQLite and serve only over HTTPS.
- Keep `MININOTE_DATA_PATH` and all overrides outside the web root.
- Set a random `MININOTE_SETUP_TOKEN` of at least 32 characters before the first web setup, then remove it after the administrator exists.
- Configure `MININOTE_BASE_URL` when the canonical host/path cannot be derived safely.
- Trust forwarded proxy headers only behind a controlled proxy that replaces client-supplied values.
- On non-Apache servers, explicitly deny direct access to `app/`, `config.php`, dotfiles and legacy runtime directories.
- Never commit SQLite files, uploads, plugins, backups, logs, secret keys, sessions or production configuration.
- Treat every enabled plugin as trusted PHP code with the same authority as MiniNote itself.

## Controls in 1.6.2

- CSRF validation on ordinary state changes; POST-only authenticated PWA share target with SameSite session protection.
- `password_hash`/`password_verify`, strict cookie-only sessions and session revocation after password changes/resets.
- Persistent throttling for login/share-password attempts and rate limiting for public fetch/feedback surfaces.
- First-admin setup is closed unless a one-time setup token is configured; attempts are IP-throttled.
- Owner-scoped CRUD checks, module/RBAC checks and admin-only global Backup/update/plugin/user administration.
- Password and expiry checks reused by share HTML, media, feedback and stage-comment routes.
- Rich-note allow-list sanitization; safe URL normalization; active formats such as HTML/SVG are never rendered inline from uploads.
- Private storage for database, uploads, manually published files, plugins, backups, logs and generated signing keys.
- Random tokens from `random_bytes`; share-unlock proof changes when the password hash changes.
- SSRF-aware metadata/link checks and HTTPS/host-limited GitHub updater downloads.
- ZIP traversal, duplicate-entry, symlink, file-count and uncompressed-size checks for plugins, updates and rollback.
- Atomic verified Backup/rollback generation and automatic code rollback when an update fails.
- Update packages are hash-verified before any file is copied: per-file SHA-256 from an optional `files` map in the update manifest, or a pinned whole-package hash via `update_expected_sha256`. Full cryptographic package signatures are still on the roadmap, so only install update/plugin packages from a source you trust.
- Logs redact token-like URL values and store keyed IP hashes instead of raw addresses.
- Baseline Content Security Policy plus `X-Frame-Options`, `X-Content-Type-Options`, Referrer Policy, Permissions Policy, COOP and HSTS on HTTPS.

## Operational boundaries

- A public-file token is a bearer capability. Revoke/regenerate it if it leaks.
- Backup ZIPs contain all users and may include installed plugin code. Only administrators can download them; store exported copies securely.
- Rollback restores Snapshot files and removes new paths recorded for that update. Unrelated files added by another process remain untouched, so keep a deployment-level backup as well.
- The application does not provide end-to-end encryption. A server administrator or compromised PHP process can read workspace data.
- Google Fonts is currently loaded by the main stylesheet. For a deployment requiring zero third-party requests, self-host Vazirmatn or remove that import.

## Reporting a vulnerability

Before public release, enable GitHub Private Vulnerability Reporting or publish a private security contact. Do not include working exploits, credentials, private URLs, production logs or database samples in public issues.

## 1.6.8 deployment and recovery

Forwarded headers require `trusted_proxies` (MININOTE_TRUSTED_PROXIES) in addition to trust_proxy_headers. The last hop and right-to-left chain are checked. Configure only controlled proxy networks.

Backup/restore/update coordinate application requests with flock; external filesystem writers are outside this guarantee. Restore uses a SQLite commit token and persistent file journal. It is recoverable across process interruption, not a distributed filesystem/database transaction or a power-loss guarantee. Complete SHA-256 payload maps detect integrity mismatches, not a malicious publisher. This was the 1.6.8 boundary; 1.8.0 adds pinned Ed25519 update signature verification, described below. See RELEASE-1.6.8-FA.md.

## 1.7.0 private library

Favorites are owner-scoped and have no public routes. All writes enforce CSRF, module abilities and ownership. Optimistic revisions prevent stale saves. Bulk task connections are atomic; opt-in completion is one-way and handled once per connection. Metadata HTTP requests use fixed TMDB HTTPS endpoints, verified TLS, no redirects, timeout and response-size limits; IMDb input is parsed into a TMDB external-ID query, never fetched as an arbitrary URL. The optional read token stays on the server. Metadata is suggestions, not trusted HTML. Private notes and personal ratings are excluded from metadata application.

## 1.8.0 update authentication and data recovery

Updates must pass Ed25519 verification against the currently installed public keys before backup or code mutation. The signed canonical manifest covers metadata, deletions and payload hashes; the detached signature file has its own manifest hash for compatibility with the 1.7 verifier. The initial upgrade from an unsigned release still requires authenticating the delivery source and external ZIP hash. Sodium is required for subsequent update verification. Private signing material is never included in the application package. Plugins remain explicitly trusted executable code.

Favorites use recoverable soft deletion, owner-scoped history, compare-and-swap revisions and atomic bulk/import operations. JSON imports remap ownership and local IDs and preserve existing entries. AJAX creation stores a bounded idempotency result in the same transaction as the task. Media panels are lazy-loaded only after the endpoint verifies module and entity access. Tests are CLI-only; Apache blocks tests/tools/.github as well as application internals. Apply equivalent restrictions in Nginx.


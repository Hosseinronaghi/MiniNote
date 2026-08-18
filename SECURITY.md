# Security Policy

MiniNote is designed for a single-owner/private workspace and can expose selected content through public/share routes.

## Deployment requirements

- Use PHP 8.0+ with PDO SQLite.
- Serve the application over HTTPS.
- Keep `MININOTE_DATA_PATH` outside the web root.
- Never commit `app.sqlite`, backups, private uploads, tokens, session files, server logs, or real configuration values.
- Keep the supplied `.htaccess` protections when deploying under Apache-compatible hosting.
- Review PHP upload limits and file permissions after deployment.

## Security controls in 1.4.0

- CSRF validation for state-changing form requests.
- Password hashing through PHP `password_hash` / `password_verify`.
- HTTP-only, SameSite session cookies; Secure flag on HTTPS.
- `X-Frame-Options`, `X-Content-Type-Options`, Referrer Policy and Permissions Policy headers.
- HSTS on HTTPS deployments.
- Allow-listed upload validation and non-public private storage.
- SSRF-aware link metadata/health logic inherited from the 1.3 series.
- Random share/media tokens generated with `random_bytes`.
- Owner-scoped backup downloads.

## Reporting a vulnerability

For a public repository, configure a private security contact or GitHub Private Vulnerability Reporting before announcing the project. Do not post working exploits, credentials, private data, or production database samples in public issues.

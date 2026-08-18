# Upgrade Guide — MiniNote 1.4.0

## Before upgrading

1. Back up the current SQLite database and private uploads.
2. Keep the existing `mininote-data` directory untouched.
3. Replace application files only.
4. Open the application once after deployment so schema migrations can run.
5. Open **Settings → System Health / Security Review** and resolve any red checks.

## Upgrade from 1.3.x

1. Download `mininote-php-workspace-v1.4.0.zip`.
2. Replace the web application files with the contents of `mininote-app/`.
3. Do **not** overwrite or delete the external `mininote-data` directory.
4. Sign in and open Settings.
5. Create a new 1.4.0 backup after confirming the app works.

The 1.4.0 migration adds version-history, activity-log and project-stage dependency tables. Existing content is preserved.

## Backup restore

The UI intentionally creates/downloads/deletes backups but does not perform a one-click destructive restore. To restore safely:

1. Put the site in maintenance/offline mode.
2. Make a copy of the current `mininote-data` directory.
3. Extract the selected MiniNote backup outside the web root.
4. Replace `database/app.sqlite` and, when required, the corresponding private upload tree.
5. Restore secure permissions (`0700` directories, `0600` private files where supported).
6. Bring the site online and run **Settings → System Health**.

This deliberate workflow prevents an accidental browser action from overwriting a live workspace.

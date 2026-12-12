#!/usr/bin/env sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$ROOT"

command -v php >/dev/null 2>&1 || { echo "php is required" >&2; exit 2; }
command -v node >/dev/null 2>&1 || { echo "node is required" >&2; exit 2; }
command -v rg >/dev/null 2>&1 || { echo "rg is required" >&2; exit 2; }

# Git metadata and distribution downloads are not part of the application payload.
if [ -d .git ]; then
  tmp=$(mktemp -d)
  trap 'rm -rf "$tmp"' EXIT HUP INT TERM
  git archive HEAD | tar -xf - -C "$tmp"
  rm -rf "$tmp/releases"
  (cd "$tmp" && sh tools/release-check.sh)
  exit
fi

find . -type f -name '*.php' \
  -not -path './storage/*' -not -path './files-storage/*' -not -path './plugins/*' \
  -print | sort | while IFS= read -r file; do php -l "$file" >/dev/null; done

node --check assets/js/app.js
node --check assets/js/workspace.js
node --check assets/js/work-publish.js
node --check tests/work-publication-http.cjs
node --check tests/browser-workspace.cjs
node --check sw.js
node tools/verify-signature.cjs
node -e "const fs=require('fs'); for (const f of ['manifest.webmanifest','update-manifest.json']) JSON.parse(fs.readFileSync(f,'utf8'));"
php tests/security-regression.php
php tests/text-import.php
php tests/text-import-integration.php
php tests/backup-snapshot-integration.php
php tests/workflow-integration.php
php tests/recovery-integration.php
php tests/hardening-integration.php
php tests/favorites-integration.php
php tests/library-integration.php
php tests/release-signature-integration.php
php tests/maintenance-integration.php
php tests/library-recovery-integration.php

version=$(tr -d '[:space:]' < VERSION)
manifest_version=$(node -e "process.stdout.write(String(JSON.parse(require('fs').readFileSync('update-manifest.json','utf8')).version))")
[ "$version" = "$manifest_version" ] || { echo "VERSION and update-manifest.json differ" >&2; exit 1; }
rg -q '\$schemaTarget = 193;' app/bootstrap.php || { echo "schema target is not 193" >&2; exit 1; }
if rg -n '\)[[:space:]]*:[[:space:]]*never\b' -g '*.php' .; then
  echo "PHP 8.1-only never return type found while PHP 8.0 is supported" >&2
  exit 1
fi

for forbidden in upload-api.php assets/app.css; do
  [ ! -e "$forbidden" ] || { echo "obsolete file remains: $forbidden" >&2; exit 1; }
done

if find . -type f \( -name '*.sqlite' -o -name '*.sqlite-wal' -o -name '*.sqlite-shm' -o -name '*.db' -o -name '*.log' -o -name '*.pem' -o -name '*.key' \) -print | rg -q .; then
  echo "forbidden runtime or secret-like file found" >&2
  exit 1
fi

node <<'JS'
const fs=require('fs'),crypto=require('crypto');
const manifest=JSON.parse(fs.readFileSync('update-manifest.json','utf8'));
if(!manifest.files||!Object.keys(manifest.files).length)throw new Error('Build the release hash map first');
const walk=dir=>fs.readdirSync(dir,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walk(dir+'/'+e.name):[dir+'/'+e.name]);
const actual=walk('.').map(p=>p.slice(2)).filter(p=>p!=='update-manifest.json');
if(actual.length!==Object.keys(manifest.files).length)throw new Error('Release hash map coverage differs');
for(const file of actual){if(crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex')!==manifest.files[file])throw new Error('Release hash mismatch: '+file);}
JS

echo "MiniNote release checks passed for $version"

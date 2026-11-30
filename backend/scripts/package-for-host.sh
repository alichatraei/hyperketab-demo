#!/usr/bin/env bash
# Builds a ready-to-upload zip of the backend for shared hosting (DirectAdmin) where there is
# no composer: production vendor/, published Filament assets, no .env, no tests, empty storage.
#   ./scripts/package-for-host.sh            → dist/hyperketab-backend-<date>.zip
# Upload the zip with File Manager, extract it OUTSIDE public_html (e.g. ~/hkapi) and follow DEPLOY.md.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$PWD"
STAMP="$(date +%Y%m%d-%H%M)"
BUILD="$(mktemp -d)/hkapi"
mkdir -p "$BUILD" dist

# 1. copy the source (never .env, local databases, logs, caches or dev tooling)
rsync -a \
  --exclude '.env' --exclude '.env.backup' --exclude '.env.production' \
  --exclude 'vendor/' --exclude 'node_modules/' --exclude 'dist/' --exclude 'tests/' \
  --exclude '.phpunit.cache/' --exclude '.phpunit.result.cache' --exclude 'phpunit.xml' \
  --exclude 'database/*.sqlite' --exclude 'storage/logs/*.log' \
  --exclude 'storage/framework/cache/data/*' --exclude 'storage/framework/sessions/*' \
  --exclude 'storage/framework/views/*' --exclude 'storage/app/private/*' --exclude 'storage/app/public/*' \
  --exclude 'storage/app/dev/' --exclude 'storage/app/livewire-tmp/' --exclude 'database/*.sqlite*' \
  --exclude 'bootstrap/cache/*.php' --exclude 'public/storage' --exclude 'dphp' --exclude 'scripts/' \
  "$ROOT/" "$BUILD/"

# 2. production dependencies only, optimised autoloader (runs in the PHP 8.2 Docker image)
docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer \
  -v "$HOME/.cache/hk-composer:/tmp/composer" -v "$BUILD:/app" -w /app \
  --entrypoint composer "${HK_PHP_IMAGE:-omidan-php:8.2}" \
  install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts

# 3. Filament's CSS/JS must be in public/ (they're gitignored, the host can't run artisan before .env exists)
for d in css/filament js/filament fonts/filament; do
  if [ -d "$ROOT/public/$d" ]; then mkdir -p "$BUILD/public/$d" && rsync -a "$ROOT/public/$d/" "$BUILD/public/$d/"; fi
done

# 4. keep the empty storage skeleton Laravel expects
for d in storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs bootstrap/cache; do
  mkdir -p "$BUILD/$d"; [ -f "$BUILD/$d/.gitignore" ] || printf '*\n!.gitignore\n' > "$BUILD/$d/.gitignore"
done
cp "$ROOT/.env.example" "$BUILD/.env.example"

OUT="$ROOT/dist/hyperketab-backend-$STAMP.zip"
(cd "$(dirname "$BUILD")" && zip -qr "$OUT" hkapi)
rm -rf "$(dirname "$BUILD")"
echo "✓ $OUT ($(du -h "$OUT" | cut -f1))"

#!/usr/bin/env bash
# Build a self-contained server release: production vendor/, built assets,
# no dev files. Output: dist/gatekin-server-<version>.zip
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION="${1:-$(git -C "$ROOT" describe --tags --always --dirty)}"
DIST="$ROOT/dist"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

echo "Building Gatekin server $VERSION"
# Tracked files only, so local .env, storage contents and caches never ship.
git -C "$ROOT" archive --format=tar HEAD server | tar -x -C "$STAGE"
APP="$STAGE/server"
printf '%s\n' "$VERSION" >"$APP/VERSION"

(cd "$APP" && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --quiet)
# Wayfinder needs a booted app; give it a throwaway key and SQLite database.
(cd "$APP" && cp .env.example .env && php artisan key:generate --quiet \
    && DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan wayfinder:generate --with-form >/dev/null)
(cd "$APP" && npm ci --silent && DB_CONNECTION=sqlite DB_DATABASE=:memory: npm run build --silent >/dev/null)

rm -rf "$APP/node_modules" "$APP/tests" "$APP/.env" "$APP/phpunit.xml" "$APP/phpstan.neon"
find "$APP/storage" -type f ! -name .gitignore -delete

mkdir -p "$DIST"
ZIP="$DIST/gatekin-server-$VERSION.zip"
rm -f "$ZIP"
(cd "$STAGE" && zip -qr "$ZIP" server)
echo "Wrote $ZIP ($(du -h "$ZIP" | cut -f1))"

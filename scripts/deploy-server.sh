#!/usr/bin/env bash
# Deploy a server release built by build-server.sh to shared hosting over SSH.
#
#   DEPLOY_HOST=user@host DEPLOY_PORT=65002 DEPLOY_PATH=gatekin ./scripts/deploy-server.sh [zip]
#
# Remote layout (DEPLOY_PATH relative to the SSH home):
#   releases/<version>/   one folder per deploy, the newest 3 are kept
#   shared/.env           created from .env.example on the first deploy
#   shared/storage/       logs, sessions, uploaded agent releases
#   current -> releases/<version>   switched only after migrations succeed
# Point the domain's document root at DEPLOY_PATH/current/public.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${DEPLOY_HOST:?Set DEPLOY_HOST, such as u123456789@203.0.113.10}"
DEPLOY_PORT="${DEPLOY_PORT:-65002}"
DEPLOY_PATH="${DEPLOY_PATH:-gatekin}"
ZIP="${1:-$(ls -t "$ROOT"/dist/gatekin-server-*.zip 2>/dev/null | head -1)}"
[ -f "$ZIP" ] || { echo "No release zip. Run scripts/build-server.sh first." >&2; exit 1; }

VERSION="$(basename "$ZIP" .zip | sed 's/^gatekin-server-//')-$(date -u +%Y%m%d%H%M%S)"
# DEPLOY_HOST=local deploys into a folder on this machine, for testing the script.
if [ "$DEPLOY_HOST" = local ]; then
    SSH=(bash -c 'cd ~ && eval "$0" "$@"')
    TARGET=""
    RSYNC_SSH=()
else
    SSH=(ssh -p "$DEPLOY_PORT" -o BatchMode=yes "$DEPLOY_HOST")
    TARGET="$DEPLOY_HOST:"
    RSYNC_SSH=(-e "ssh -p $DEPLOY_PORT -o BatchMode=yes")
fi
echo "Deploying $(basename "$ZIP") to $DEPLOY_HOST:$DEPLOY_PATH as $VERSION"

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
unzip -q "$ZIP" -d "$STAGE"
"${SSH[@]}" "mkdir -p '$DEPLOY_PATH/releases' '$DEPLOY_PATH/shared'"
PREVIOUS="$("${SSH[@]}" "readlink '$DEPLOY_PATH/current' || true")"
LINK=()
# Unchanged files are hard-linked to the live release, so uploads stay small.
[ -n "$PREVIOUS" ] && LINK=(--link-dest="../$(basename "$PREVIOUS")")
DEST="$DEPLOY_PATH/releases/$VERSION/"
[ "$DEPLOY_HOST" = local ] && [ "${DEST#/}" = "$DEST" ] && DEST="$HOME/$DEST"
rsync -az --delete ${RSYNC_SSH[@]+"${RSYNC_SSH[@]}"} ${LINK[@]+"${LINK[@]}"} "$STAGE/server/" "$TARGET$DEST"

"${SSH[@]}" "bash -s -- '$DEPLOY_PATH' '$VERSION'" <<'REMOTE'
set -euo pipefail
base="$1"; version="$2"
cd "$base"
release="releases/$version"

# Shared state survives every deploy.
if [ ! -d shared/storage ]; then
    cp -R "$release/storage" shared/storage
fi
mkdir -p shared/storage/app/private shared/storage/framework/{cache,sessions,views} shared/storage/logs
first=0
if [ ! -f shared/.env ]; then
    cp "$release/.env.example" shared/.env
    first=1
fi
rm -rf "$release/storage"
ln -s ../../shared/storage "$release/storage"
ln -sfn ../../shared/.env "$release/.env"

cd "$release"
if [ "$first" = 1 ]; then
    php artisan key:generate --force
    php artisan gatekin:keys
    echo "First deploy: fill in APP_URL, DB_* and MAIL_* in $base/shared/.env, then deploy again."
    exit 0
fi
php artisan migrate --force
php artisan optimize:clear >/dev/null
php artisan optimize
cd ../..

# Switch atomically, then drop old releases.
ln -sfn "$release" current.tmp && mv -Tf current.tmp current 2>/dev/null || { rm -f current; mv current.tmp current; }
ls -1t releases | tail -n +4 | while read -r old; do rm -rf "releases/$old"; done
php current/artisan queue:restart >/dev/null 2>&1 || true
echo "Live: $version"
REMOTE

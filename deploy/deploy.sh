#!/usr/bin/env bash
#
# Zero-downtime deploy for Upentra itself (Envoyer / Ploi / Laravel Cloud style).
#
#   $DEPLOY_PATH/
#     releases/20261201120000/   one folder per deploy (a fresh git checkout)
#     shared/.env                lives across releases
#     shared/storage/            lives across releases (logs, sessions, uploads, install marker)
#     current -> releases/...    the web server's document root is current/public
#
# The new release is built and migrated next to the live one, then `current` is
# swapped atomically, so visitors never see a half-built app.
#
# Usage:
#   deploy/deploy.sh                 deploy $DEPLOY_BRANCH (default main)
#   deploy/deploy.sh --rollback      point `current` back at the previous release
#
# Settings (environment variables):
#   DEPLOY_PATH       required, e.g. /home/upentra/upentra
#   DEPLOY_REPO       required for the first deploy, e.g. git@github.com:acme/upentra.git
#   DEPLOY_BRANCH     default: main
#   DEPLOY_COMMIT     optional exact commit to deploy (CI passes $GITHUB_SHA)
#   KEEP_RELEASES     default: 5
#   PHP_BIN           default: php
#   COMPOSER_BIN      default: composer
#   NODE_PM           pnpm | npm (default: pnpm when pnpm-lock.yaml exists, else npm)
#   SKIP_ASSETS=1     skip the Node build (assets built in CI and copied in)
#   SKIP_MIGRATE=1    skip `migrate --force`
#   PHP_FPM_SERVICE   optional, e.g. php8.4-fpm: reloaded after the swap (clears opcache)
#   HEALTHCHECK_URL   optional, e.g. https://panel.example.com/up: checked after the swap
#
set -Eeuo pipefail

log() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
die() { printf '\033[1;31mxx\033[0m %s\n' "$*" >&2; exit 1; }

: "${DEPLOY_PATH:?Set DEPLOY_PATH, e.g. /home/upentra/upentra}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"
KEEP_RELEASES="${KEEP_RELEASES:-5}"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"

RELEASES="$DEPLOY_PATH/releases"
SHARED="$DEPLOY_PATH/shared"
CURRENT="$DEPLOY_PATH/current"
REPO_CACHE="$DEPLOY_PATH/repo"

artisan() { "$PHP_BIN" "$1/artisan" "${@:2}"; }

# Atomic swap: build the new link beside `current`, then rename over it.
switch_current() {
    local target="$1"
    ln -sfn "$target" "$CURRENT.tmp"
    mv -Tf "$CURRENT.tmp" "$CURRENT"
}

restart_workers() {
    local dir="$1"
    log "Restarting queue workers, Horizon and Reverb"
    artisan "$dir" queue:restart || true
    if artisan "$dir" list --raw 2>/dev/null | grep -q '^horizon:terminate'; then
        artisan "$dir" horizon:terminate || true
    fi
    if artisan "$dir" list --raw 2>/dev/null | grep -q '^reverb:restart'; then
        artisan "$dir" reverb:restart || true
    fi
    if [[ -n "${PHP_FPM_SERVICE:-}" ]]; then
        log "Reloading $PHP_FPM_SERVICE (clears opcache)"
        sudo -n systemctl reload "$PHP_FPM_SERVICE" || log "Could not reload $PHP_FPM_SERVICE; reload it yourself if opcache.validate_timestamps=0"
    fi
}

healthcheck() {
    [[ -z "${HEALTHCHECK_URL:-}" ]] && return 0
    log "Health check $HEALTHCHECK_URL"
    curl --fail --silent --show-error --max-time 15 --retry 3 --retry-delay 2 "$HEALTHCHECK_URL" > /dev/null
}

rollback() {
    [[ -L "$CURRENT" ]] || die "No current release to roll back from."
    local live previous
    live="$(readlink -f "$CURRENT")"
    previous="$(ls -1d "$RELEASES"/*/ 2>/dev/null | sed 's#/$##' | sort | grep -v -x "$live" | awk -v live="$live" '$0 < live' | tail -n 1)"
    [[ -n "$previous" ]] || die "No older release to roll back to."
    log "Rolling back $(basename "$live") -> $(basename "$previous")"
    switch_current "$previous"
    restart_workers "$CURRENT"
    healthcheck
    log "Rolled back. Note: database migrations are not reversed; run migrate:rollback yourself if needed."
}

if [[ "${1:-}" == "--rollback" ]]; then
    rollback
    exit 0
fi

mkdir -p "$RELEASES" "$SHARED"

# One deploy at a time.
exec 9> "$DEPLOY_PATH/.deploy.lock"
flock -n 9 || die "Another deploy is running."

RELEASE_NAME="$(date -u +%Y%m%d%H%M%S)"
RELEASE="$RELEASES/$RELEASE_NAME"

cleanup_failed() {
    local status=$?
    if [[ $status -ne 0 && -d "$RELEASE" && "$(readlink -f "$CURRENT" 2>/dev/null)" != "$RELEASE" ]]; then
        log "Deploy failed; removing unfinished release $RELEASE_NAME (live site untouched)"
        rm -rf "$RELEASE"
    fi
}
trap cleanup_failed EXIT

# 1. Code: a bare mirror is fetched once and cloned locally for each release (fast).
if [[ ! -d "$REPO_CACHE" ]]; then
    : "${DEPLOY_REPO:?Set DEPLOY_REPO for the first deploy}"
    log "Mirroring $DEPLOY_REPO"
    git clone --mirror "$DEPLOY_REPO" "$REPO_CACHE"
fi
log "Fetching $DEPLOY_BRANCH"
git -C "$REPO_CACHE" remote update --prune
git clone --quiet --branch "$DEPLOY_BRANCH" "$REPO_CACHE" "$RELEASE"
if [[ -n "${DEPLOY_COMMIT:-}" ]]; then
    git -C "$RELEASE" checkout --quiet "$DEPLOY_COMMIT"
fi
log "Release $RELEASE_NAME at $(git -C "$RELEASE" rev-parse --short HEAD): $(git -C "$RELEASE" log -1 --format=%s)"

# 2. Shared files: .env and storage/ live outside the release.
if [[ ! -d "$SHARED/storage" ]]; then
    log "First deploy: seeding shared/storage"
    if [[ -d "$RELEASE/storage" ]]; then
        cp -R "$RELEASE/storage" "$SHARED/storage"
    else
        mkdir -p "$SHARED/storage"
    fi
fi
mkdir -p "$SHARED/storage/app/public" "$SHARED/storage/framework/"{cache/data,sessions,views} "$SHARED/storage/logs"
rm -rf "$RELEASE/storage"
ln -s "$SHARED/storage" "$RELEASE/storage"

if [[ ! -f "$SHARED/.env" ]]; then
    die "Create $SHARED/.env first (start from .env.example; set APP_KEY with: php artisan key:generate --show)."
fi
ln -s "$SHARED/.env" "$RELEASE/.env"

# 3. Dependencies and assets.
log "composer install"
"$COMPOSER_BIN" install --working-dir="$RELEASE" --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress

if [[ "${SKIP_ASSETS:-0}" != "1" ]]; then
    # VITE_* values are baked into the assets at build time. Without a Reverb key the panel has no
    # live updates (pages fall back to polling and the web terminal is off).
    if ! grep -Eq '^VITE_REVERB_APP_KEY=.+' "$SHARED/.env"; then
        log "Warning: VITE_REVERB_APP_KEY is empty in $SHARED/.env, so live updates and the web terminal will be off. Set the REVERB_* and VITE_REVERB_* values (see .env.example)."
    fi
    NODE_PM="${NODE_PM:-$([[ -f "$RELEASE/pnpm-lock.yaml" ]] && echo pnpm || echo npm)}"
    log "Building assets with $NODE_PM"
    if [[ "$NODE_PM" == "pnpm" ]]; then
        (cd "$RELEASE" && pnpm install --frozen-lockfile && pnpm run build)
    else
        (cd "$RELEASE" && npm ci && npm run build)
    fi
    rm -rf "$RELEASE/node_modules"
fi

# 4. Database and caches, still beside the live release.
if [[ "${SKIP_MIGRATE:-0}" != "1" ]]; then
    log "Migrating"
    artisan "$RELEASE" migrate --force
fi
# Migrating already adds new marketplace templates; this also covers SKIP_MIGRATE=1 and
# prints what was added. It never changes templates an admin edited or retired.
log "Syncing marketplace templates"
artisan "$RELEASE" upentra:sync-templates || log "Some marketplace templates were skipped (see above); deploy continues"
log "Caching config, routes, views and events"
artisan "$RELEASE" optimize
artisan "$RELEASE" storage:link --force > /dev/null 2>&1 || true

# 5. Go live.
log "Switching current -> $RELEASE_NAME"
switch_current "$RELEASE"
restart_workers "$CURRENT"

if ! healthcheck; then
    log "Health check failed; rolling back"
    rollback
    exit 1
fi

# 6. Keep the newest $KEEP_RELEASES releases (never the live one).
live="$(readlink -f "$CURRENT")"
ls -1d "$RELEASES"/*/ | sed 's#/$##' | sort -r | tail -n +"$((KEEP_RELEASES + 1))" | while read -r old; do
    [[ "$old" == "$live" ]] && continue
    log "Removing old release $(basename "$old")"
    rm -rf "$old"
done

# A bare `location /app` (prefix match) also swallows the panel's /apps pages and sends them to Reverb.
if grep -rqsE 'location[[:space:]]+/app[[:space:]]*\{' /etc/nginx/ 2> /dev/null; then
    log "Warning: an Nginx site has 'location /app {', which also catches /apps (App Platform shows \"Not found.\"). Change it to 'location ^~ /app/ {' and reload Nginx."
fi

log "Deployed $RELEASE_NAME. First deploy? Open the site and finish /install."

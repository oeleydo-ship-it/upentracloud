set -euo pipefail
# php-fpm runs as www-data; upentra is in that group. Files created here stay group-writable.
umask 002
app=@sh($appPath)
release=@sh($release)
cd "$release"
ln -sfn "$app/shared/.env" "$release/.env"
if [ ! -d "$app/shared/storage" ]; then
    mkdir -p "$app/shared/storage"
    if [ -d "$release/storage" ]; then cp -a "$release/storage/." "$app/shared/storage/"; fi
fi
mkdir -p "$app/shared/storage/framework/cache" "$app/shared/storage/framework/sessions" "$app/shared/storage/framework/views" "$app/shared/storage/logs" "$app/shared/storage/app/public"
rm -rf "$release/storage"
ln -sfn "$app/shared/storage" "$release/storage"
mkdir -p "$release/bootstrap/cache"
# Let php-fpm write logs, sessions, cache and compiled views; setgid keeps new files in www-data.
# Files already created by www-data (like storage/logs/laravel.log) can't be chgrp'd by upentra, which is fine.
chgrp -R www-data "$app/shared/storage" "$release/bootstrap/cache" 2>/dev/null || true
chmod -R g+rwX "$app/shared/storage" "$release/bootstrap/cache" 2>/dev/null || true
find "$app/shared/storage" "$release/bootstrap/cache" -type d -exec chmod g+s {} + 2>/dev/null || true
PHP_BIN=@sh($phpBin ?? 'php8.4')
COMPOSER_BIN=$(command -v composer)
"$PHP_BIN" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction
if ! grep -qE '^APP_KEY="?base64:.+' "$app/shared/.env" 2>/dev/null; then
    "$PHP_BIN" artisan key:generate --force --no-interaction || true
fi
{{-- Checked in vendor, not composer.json: a package only in require-dev is listed there but not installed by --no-dev. --}}
@foreach ($laravelPackages ?? [] as $pkg)
if [ ! -d @sh('vendor/' . $pkg) ]; then
    "$PHP_BIN" "$COMPOSER_BIN" require @sh($pkg) --no-interaction --update-no-dev
fi
@endforeach
@if (($dashboardInstall ?? null) !== null)
{!! $dashboardInstall !!}
@endif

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
chgrp -R www-data "$app/shared/storage" "$release/bootstrap/cache"
chmod -R g+rwX "$app/shared/storage" "$release/bootstrap/cache"
find "$app/shared/storage" "$release/bootstrap/cache" -type d -exec chmod g+s {} +
composer install --no-dev --optimize-autoloader --no-interaction

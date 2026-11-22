set -euo pipefail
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
composer install --no-dev --optimize-autoloader --no-interaction

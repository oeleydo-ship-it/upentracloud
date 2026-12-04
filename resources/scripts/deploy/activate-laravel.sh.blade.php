set -euo pipefail
# Cached config and views must stay writable by php-fpm (www-data group).
umask 002
app=@sh($appPath)
release=@sh($release)
cd "$release"
php artisan optimize
php artisan migrate --force
php artisan storage:link
@include('scripts::deploy.run-post-deploy')
php artisan queue:restart
echo "::previous:: $(readlink "$app/current" 2>/dev/null || true)"
ln -sfn "$release" "$app/current.next"
mv -Tf "$app/current.next" "$app/current"
@if ($reloadFpm)
sudo systemctl reload php8.4-fpm
@endif

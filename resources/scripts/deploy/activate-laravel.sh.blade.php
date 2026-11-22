set -euo pipefail
app=@sh($appPath)
release=@sh($release)
cd "$release"
php artisan optimize
php artisan migrate --force
php artisan storage:link
php artisan queue:restart
echo "::previous:: $(readlink "$app/current" 2>/dev/null || true)"
ln -sfn "$release" "$app/current.next"
mv -Tf "$app/current.next" "$app/current"
@if ($reloadFpm)
sudo systemctl reload php8.4-fpm
@endif

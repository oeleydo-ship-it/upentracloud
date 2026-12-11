set -euo pipefail
# Cached config and views must stay writable by php-fpm (www-data group).
umask 002
app=@sh($appPath)
release=@sh($release)
PHP_BIN=@sh($phpBin ?? 'php8.4')
FPM_SERVICE=@sh($fpmService ?? 'php8.4-fpm')
cd "$release"
"$PHP_BIN" artisan optimize
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan storage:link
@include('scripts::deploy.run-post-deploy')
previous=$(readlink "$app/current" 2>/dev/null || true)
echo "::previous:: $previous"
ln -sfn "$release" "$app/current.next"
mv -Tf "$app/current.next" "$app/current"
# After the switch, so Supervisor starts the workers again in the new release.
"$PHP_BIN" artisan queue:restart || true
if [ -d "$release/vendor/laravel/horizon" ]; then
    "$PHP_BIN" artisan horizon:terminate || true
fi
if [ -d "$release/vendor/laravel/reverb" ]; then
    "$PHP_BIN" artisan reverb:restart || true
fi
@if ($reloadFpm)
if ! sudo systemctl reload "$FPM_SERVICE"; then
    if [ -n "$previous" ] && [ -d "$previous" ]; then
        ln -sfn "$previous" "$app/current.next"
        mv -Tf "$app/current.next" "$app/current"
    fi
    echo "Failed to reload ${FPM_SERVICE}; restored previous release." >&2
    exit 1
fi
@endif

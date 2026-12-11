set -euo pipefail
# Zero-downtime same-server site clone. Source site is read-only and never stopped.
umask 002
src=@sh($sourcePath)
dst=@sh($targetPath)
release=@sh($release)

src_current=$(readlink -f "$src/current" 2>/dev/null || true)
if [ -z "$src_current" ] || [ ! -d "$src_current" ]; then
    echo "Source site has no live release at $src/current." >&2
    exit 1
fi

mkdir -p "$release" "$dst/shared"
cp -a "$src_current/." "$release/"

if [ -d "$src/shared/storage" ]; then
    mkdir -p "$dst/shared/storage"
    cp -a "$src/shared/storage/." "$dst/shared/storage/" 2>/dev/null || true
fi

if [ -f "$dst/shared/.env" ]; then
    ln -sfn "$dst/shared/.env" "$release/.env"
fi

if [ -d "$dst/shared/storage" ]; then
    rm -rf "$release/storage"
    ln -sfn "$dst/shared/storage" "$release/storage"
    chgrp -R www-data "$dst/shared/storage" "$release/bootstrap/cache" 2>/dev/null || true
    chmod -R g+rwX "$dst/shared/storage" "$release/bootstrap/cache" 2>/dev/null || true
fi

@if ($isLaravel ?? false)
PHP_BIN=@sh($phpBin ?? 'php8.4')
FPM_SERVICE=@sh($fpmService ?? 'php8.4-fpm')
cd "$release"
"$PHP_BIN" artisan storage:link 2>/dev/null || true
"$PHP_BIN" artisan optimize:clear 2>/dev/null || true
"$PHP_BIN" artisan optimize 2>/dev/null || true
@endif

ln -sfn "$release" "$dst/current.next"
mv -Tf "$dst/current.next" "$dst/current"

@if ($isLaravel ?? false)
sudo systemctl reload "$FPM_SERVICE"
@endif
echo "Cloned release to $release."

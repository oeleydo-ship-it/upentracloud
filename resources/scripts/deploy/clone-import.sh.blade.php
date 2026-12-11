set -euo pipefail
# Zero-downtime extraction and activation of a cross-server cloned site archive.
umask 002
dst=@sh($targetPath)
release=@sh($release)
archive=@sh($archivePath)

mkdir -p "$release" "$dst/shared"
staging=$(mktemp -d)
trap 'rm -rf "$staging" "$archive"' EXIT

tar -xzf "$archive" -C "$staging"
if [ -d "$staging/release" ]; then
    cp -a "$staging/release/." "$release/"
fi
if [ -d "$staging/storage" ]; then
    mkdir -p "$dst/shared/storage"
    cp -a "$staging/storage/." "$dst/shared/storage/" 2>/dev/null || true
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
echo "Imported and activated cloned release at $release."

set -euo pipefail
app=@sh($appPath)
release=@sh($release)
if [ ! -d "$release" ]; then
    echo 'That release is no longer on the server.' >&2
    exit 1
fi
ln -sfn "$release" "$app/current.next"
mv -Tf "$app/current.next" "$app/current"
@if ($reloadFpm)
sudo systemctl reload php8.4-fpm
@endif

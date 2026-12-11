set -euo pipefail
# Zero-downtime read-only archive of source site release + shared storage for cross-server transfer.
umask 077
src=@sh($sourcePath)
archive=@sh($archivePath)

src_current=$(readlink -f "$src/current" 2>/dev/null || true)
if [ -z "$src_current" ] || [ ! -d "$src_current" ]; then
    echo "Source site has no live release at $src/current." >&2
    exit 1
fi

staging=$(mktemp -d)
trap 'rm -rf "$staging"' EXIT
mkdir -p "$staging/release"
cp -a "$src_current/." "$staging/release/"
rm -f "$staging/release/.env"

if [ -d "$src/shared/storage" ]; then
    mkdir -p "$staging/storage"
    cp -a "$src/shared/storage/." "$staging/storage/" 2>/dev/null || true
fi

install -d -m 700 "$(dirname "$archive")"
tar -czf "$archive" -C "$staging" .
chmod 600 "$archive"
echo "Exported archive to $archive."

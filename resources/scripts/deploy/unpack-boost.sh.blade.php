set -euo pipefail
{{-- On the customer's server: replace the cloned release with the one built on the boost machine. --}}
release=@sh($release)
archive=$(mktemp)
trap 'rm -f "$archive"' EXIT
curl -fsSL --retry 3 -o "$archive" @sh($getUrl)
if ! printf '%s  %s\n' @sh($sha256) "$archive" | sha256sum -c --status; then
    echo "The downloaded build didn't match its checksum." >&2
    exit 4
fi
find "$release" -mindepth 1 -delete
tar -xzf "$archive" -C "$release"
ln -sfn @sh($appPath.'/shared/.env.node') "$release/.env"
echo "Unpacked the build from the build machine."

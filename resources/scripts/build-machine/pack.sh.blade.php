set -euo pipefail
{{-- On the build machine: archive the built release (no .git, no .env link, no deploy key) and PUT it to the bucket. --}}
release=/root/build/app
archive=/root/build/release.tar.gz
rm -f "$release/.env" /root/build/.deploy_key
rm -rf "$release/.git"
tar -czf "$archive" -C "$release" .
{{-- The app's env file and the deploy key never travel in the archive. --}}
if tar -tzf "$archive" | grep -qE '(^|/)(\.env\.node|\.deploy_key)$'; then
    echo "Build machine: the archive contained the app's env file or deploy key; refusing to ship it." >&2
    exit 3
fi
echo "Build machine: archive is $(du -h "$archive" | cut -f1)."
curl -fsS --retry 3 -X PUT -H 'Content-Type: application/gzip' -T "$archive" @sh($putUrl) >/dev/null
echo "::sha256:: $(sha256sum "$archive" | cut -d' ' -f1)"

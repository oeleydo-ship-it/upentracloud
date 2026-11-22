set -euo pipefail
app=@sh($appPath)
release=@sh($release)
web=@sh($webDirectory)
if [ ! -d "$release/$web" ]; then
    echo "The build didn't create the $web folder." >&2
    exit 1
fi
echo "::previous:: $(readlink "$app/current" 2>/dev/null || true)"
ln -sfn "$release" "$app/current.next"
mv -Tf "$app/current.next" "$app/current"

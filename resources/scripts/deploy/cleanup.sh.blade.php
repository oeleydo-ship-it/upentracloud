set -euo pipefail
# Keeps the current release and the listed ones (the last successful deploys); removes the rest.
app=@sh($appPath)
current=$(basename "$(readlink "$app/current" 2>/dev/null || echo none)")
keep=(
@foreach ($keepReleases as $keepRelease)
    @sh($keepRelease)
@endforeach
)
for dir in "$app"/releases/*/; do
    [ -d "$dir" ] || continue
    name=$(basename "$dir")
    [ "$name" = "$current" ] && continue
    case " ${keep[*]} " in *" $name "*) continue ;; esac
    rm -rf "$dir"
done

set -euo pipefail
# Runs as root. Stops the app's processes and removes its nginx site, certificates, files and logs.
# Every step runs even when an earlier one fails (a broken neighbour site, a stuck container),
# so the app's folder is always removed; failed steps are listed and the script exits 1 so the
# caller keeps the clean-up retryable. The site goes first: certificates are deleted only once
# nginx has reloaded without it, so a site never points at a deleted certificate.
slug=@sh($slug)
app=@sh($appPath)
[[ "$slug" =~ ^[a-z0-9][a-z0-9-]*$ && "$app" == "/home/upentra/apps/$slug" && "$(realpath -m -- "$app")" == "$app" ]] || { echo "Refusing to remove unexpected path: $app" >&2; exit 1; }
failed=()
rm -f @sh('/etc/nginx/sites-enabled/upentra-'.$slug.'.conf') @sh('/etc/nginx/sites-available/upentra-'.$slug.'.conf') @sh('/etc/nginx/upentra/'.$slug.'.upstream') || failed+=("nginx site")
# Best-effort here: a failure must not stop the clean-up below.
(
@include('scripts::deploy.heal-nginx-certificates', ['slug' => $slug])
) || true
nginx_reloaded=1
if command -v nginx >/dev/null; then
    if ! { nginx -t && systemctl reload nginx; }; then nginx_reloaded=0; failed+=("nginx reload"); fi
fi
# Inventory by exact Compose project label, even if the release or compose file is gone.
if command -v docker >/dev/null; then
    projects=("$slug-blue" "$slug-green")
@if (($project ?? null) !== null)
    projects+=("$slug-app")
@endif
    for project in "${projects[@]}"; do
        label="label=com.docker.compose.project=$project"
        containers=$(docker ps -aq --filter "$label") || failed+=("docker containers $project")
        for id in $containers; do docker rm -fv "$id" >/dev/null || failed+=("container $id"); done
        volumes=$(docker volume ls -q --filter "$label") || failed+=("docker volumes $project")
        for volume in $volumes; do docker volume rm "$volume" >/dev/null || failed+=("volume $volume"); done
        networks=$(docker network ls -q --filter "$label") || failed+=("docker networks $project")
        for network in $networks; do docker network rm "$network" >/dev/null || failed+=("network $network"); done
    done
    for color in blue green; do
        name="$slug-$color"
        ids=$(docker ps -aq --filter "name=^/${name}$") || failed+=("docker containers $name")
        for id in $ids; do docker rm -fv "$id" >/dev/null || failed+=("container $name"); done
        image=$(docker image ls -q "upentra/$name:latest") || image=""
        if [ -n "$image" ]; then docker image rm "upentra/$name:latest" >/dev/null || failed+=("image $name"); fi
    done
fi
for color in blue green; do
    sudo -u upentra -H bash -c 'if command -v pm2 >/dev/null && pm2 describe "$1" >/dev/null 2>&1; then pm2 delete "$1" && pm2 save --force; fi' _ "$slug-$color" </dev/null >/dev/null || failed+=("pm2 $slug-$color")
    rm -f /home/upentra/.pm2/logs/"$slug-$color"-{out,error}.log || true
done
if [ "$nginx_reloaded" = 1 ]; then
@foreach ($certificates ?? [] as $hostname)
    if [ -e @sh('/etc/letsencrypt/renewal/'.$hostname.'.conf') ] && ! grep -sFl -- @sh('/etc/letsencrypt/live/'.$hostname.'/') /etc/nginx/sites-enabled/* >/dev/null; then
        certbot delete --cert-name @sh($hostname) --non-interactive || failed+=(@sh('certificate '.$hostname))
    fi
@endforeach
    :
fi
rm -f /etc/nginx/upentra/"$slug".{htpasswd,horizon.htpasswd,pulse.htpasswd} || true
rm -f /var/log/nginx/upentra-"$slug".{access,error}.log{,.[0-9]*} || true
# The folder (releases/, shared/, .deploy_key) goes whatever failed above.
rm -rf -- "$app" || true
if [ -e "$app" ]; then failed+=("app folder $app"); fi
if [ "${#failed[@]}" -gt 0 ]; then
    printf 'Clean-up incomplete: %s\n' "$(IFS=,; echo "${failed[*]}")" >&2
    exit 1
fi
echo "Removed $app"

set -euo pipefail
# Runs as root. Stops the app's processes and removes its nginx site, certificates and files.
# The site goes first: its certificates are deleted below, and stopping containers can be slow
# enough to time this script out, which must never leave a site pointing at a deleted certificate.
slug=@sh($slug)
app=@sh($appPath)
[[ "$slug" =~ ^[a-z0-9][a-z0-9-]*$ && "$app" == "/home/upentra/apps/$slug" && "$(realpath -m -- "$app")" == "$app" ]] || exit 1
rm -f @sh('/etc/nginx/sites-enabled/upentra-'.$slug.'.conf') @sh('/etc/nginx/sites-available/upentra-'.$slug.'.conf') @sh('/etc/nginx/upentra/'.$slug.'.upstream')
# Best-effort here: a failure must not stop the clean-up below.
(
@include('scripts::deploy.heal-nginx-certificates', ['slug' => $slug])
) || true
if command -v nginx >/dev/null; then nginx -t && systemctl reload nginx || exit 1; fi
# Inventory by exact Compose project label, even if the release or compose file is gone.
if command -v docker >/dev/null; then
    projects=("$slug-blue" "$slug-green")
@if (($project ?? null) !== null)
    projects+=("$slug-app")
@endif
    for project in "${projects[@]}"; do
        label="label=com.docker.compose.project=$project"
        containers=$(docker ps -aq --filter "$label")
        for id in $containers; do docker rm -fv "$id"; done
        volumes=$(docker volume ls -q --filter "$label")
        for volume in $volumes; do docker volume rm "$volume"; done
        networks=$(docker network ls -q --filter "$label")
        for network in $networks; do docker network rm "$network"; done
    done
    for color in blue green; do
        name="$slug-$color"
        ids=$(docker ps -aq --filter "name=^/${name}$")
        for id in $ids; do docker rm -fv "$id"; done
        image=$(docker image ls -q "upentra/$name:latest")
        if [ -n "$image" ]; then docker image rm "upentra/$name:latest"; fi
    done
fi
for color in blue green; do
    sudo -u upentra -H bash -c 'if command -v pm2 >/dev/null && pm2 describe "$1" >/dev/null 2>&1; then pm2 delete "$1" && pm2 save --force; fi' _ "$slug-$color" </dev/null
    rm -f /home/upentra/.pm2/logs/"$slug-$color"-{out,error}.log
done
@foreach ($certificates as $hostname)
if [ -e @sh('/etc/letsencrypt/renewal/'.$hostname.'.conf') ] && ! grep -sFl -- @sh('/etc/letsencrypt/live/'.$hostname.'/') /etc/nginx/sites-enabled/* >/dev/null; then
    certbot delete --cert-name @sh($hostname) --non-interactive
fi
@endforeach
rm -f /etc/nginx/upentra/"$slug".{htpasswd,horizon.htpasswd,pulse.htpasswd}
rm -f /var/log/nginx/upentra-"$slug".{access,error}.log{,.[0-9]*}
rm -rf -- "$app"

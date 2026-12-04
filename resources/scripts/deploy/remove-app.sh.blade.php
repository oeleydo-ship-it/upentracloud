set -euo pipefail
# Runs as root. Stops the app's processes and removes its nginx site, certificates and files.
# The site goes first: its certificates are deleted below, and stopping containers can be slow
# enough to time this script out, which must never leave a site pointing at a deleted certificate.
rm -f @sh('/etc/nginx/sites-enabled/upentra-'.$slug.'.conf') @sh('/etc/nginx/sites-available/upentra-'.$slug.'.conf') @sh('/etc/nginx/upentra/'.$slug.'.upstream')
# Best-effort here: a failure must not stop the clean-up below.
(
@include('scripts::deploy.heal-nginx-certificates', ['slug' => $slug])
) || true
if nginx -t >/dev/null 2>&1; then systemctl reload nginx || true; fi
@if (($project ?? null) !== null)
# Marketplace app: its data lives in the project's named volumes; deleting the app deletes them.
docker compose -p @sh($project) down -v --remove-orphans >/dev/null 2>&1 || true
@endif
for color in blue green; do
    sudo -u upentra -H bash -c 'pm2 delete "$1" >/dev/null 2>&1; pm2 save --force >/dev/null 2>&1' _ @sh($slug)"-$color" </dev/null || true
    docker compose -p @sh($slug)"-$color" down --remove-orphans >/dev/null 2>&1 || true
    docker rm -f @sh($slug)"-$color" >/dev/null 2>&1 || true
done
@foreach ($certificates as $hostname)
certbot delete --cert-name @sh($hostname) --non-interactive >/dev/null 2>&1 || true
@endforeach
app=@sh($appPath)
# Only ever one app's own folder.
case "$app" in
    /home/upentra/apps/[a-z0-9]*) ;;
    *) echo "Refusing to remove $app" >&2; exit 1 ;;
esac
case "$app" in */*/../*|*/..|*/./*) echo "Refusing to remove $app" >&2; exit 1 ;; esac
rm -rf "$app"

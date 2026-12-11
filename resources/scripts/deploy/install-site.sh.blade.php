set -euo pipefail
# Runs as root. Installs the nginx site, keeping the previous one if nginx rejects it.
site=@sh('/etc/nginx/sites-available/upentra-'.$slug.'.conf')
enabled=@sh('/etc/nginx/sites-enabled/upentra-'.$slug.'.conf')
upstream=@sh('/etc/nginx/upentra/'.$slug.'.upstream')
htpasswd_file=@sh('/etc/nginx/upentra/'.$slug.'.htpasswd')
install -d -m 755 /etc/nginx/upentra /var/www/letsencrypt
if [ ! -f /etc/nginx/conf.d/upentra-upgrade.conf ]; then
    printf 'map $http_upgrade $connection_upgrade {\n    default upgrade;\n    %s close;\n}\n' "''" > /etc/nginx/conf.d/upentra-upgrade.conf
fi
@if (($upstreamPort ?? null) !== null)
if [ ! -s "$upstream" ]; then
    printf 'server 127.0.0.1:%s;\n' @sh((string) $upstreamPort) > "$upstream"
fi
@endif
@if (($htpasswd ?? null) !== null)
ht_tmp=$(umask 077 && mktemp)
chmod 600 "$ht_tmp"
printf '%s' @sh($htpasswd) | base64 -d > "$ht_tmp"
install -m 640 -o root -g www-data "$ht_tmp" "$htpasswd_file"
rm -f "$ht_tmp"
@else
rm -f "$htpasswd_file"
@endif
@foreach (($dashboardHtpasswd ?? []) as $dashboard => $dashboardFile)
@if ($dashboardFile !== null)
dashboard_tmp=$(umask 077 && mktemp)
chmod 600 "$dashboard_tmp"
printf '%s' @sh($dashboardFile) | base64 -d > "$dashboard_tmp"
install -m 640 -o root -g www-data "$dashboard_tmp" @sh('/etc/nginx/upentra/'.$slug.'.'.$dashboard.'.htpasswd')
rm -f "$dashboard_tmp"
@else
rm -f @sh('/etc/nginx/upentra/'.$slug.'.'.$dashboard.'.htpasswd')
@endif
@endforeach
@if (($originCertificate ?? null) !== null && ($originKey ?? null) !== null)
# Cloudflare origin certificate for free addresses (trusted by Cloudflare only). Not printed.
install -d -m 750 -o root -g www-data /etc/upentra/certs
cert_tmp=$(umask 077 && mktemp)
key_tmp=$(umask 077 && mktemp)
chmod 600 "$cert_tmp" "$key_tmp"
printf '%s' @sh($originCertificate) | base64 -d > "$cert_tmp"
printf '%s' @sh($originKey) | base64 -d > "$key_tmp"
install -m 644 -o root -g root "$cert_tmp" /etc/upentra/certs/cloudflare-origin.pem
install -m 600 -o root -g root "$key_tmp" /etc/upentra/certs/cloudflare-origin.key
rm -f "$cert_tmp" "$key_tmp"
@endif
backup=$(mktemp)
if [ -f "$site" ]; then cp "$site" "$backup"; fi
printf '%s' @sh(base64_encode($config ?? '')) | base64 -d > "$site.next"
mv -f "$site.next" "$site"
ln -sfn "$site" "$enabled"
@include('scripts::deploy.heal-nginx-certificates', ['slug' => $slug])
# Visitors' real IPs behind Cloudflare's proxy (CF-Connecting-IP, trusted from Cloudflare's
# ranges only). Kept apart from the site: if the server's own nginx config already sets
# real_ip_header, this is left out instead of blocking the site.
realip=/etc/nginx/conf.d/upentra-cloudflare-realip.conf
realip_tmp=$(mktemp)
printf '%s' @sh(base64_encode(\App\Domains\Domains\Support\CloudflareNetwork::nginxRealIpConfig())) | base64 -d > "$realip_tmp"
if ! cmp -s "$realip_tmp" "$realip"; then
    realip_backup=$(mktemp)
    if [ -f "$realip" ]; then cp "$realip" "$realip_backup"; fi
    install -m 644 "$realip_tmp" "$realip"
    if nginx -t >/dev/null 2>&1; then :; else
        if [ -s "$realip_backup" ]; then cp "$realip_backup" "$realip"; else rm -f "$realip"; fi
        echo "Skipped Cloudflare real IP settings: nginx rejected them alongside this server's own config." >&2
    fi
    rm -f "$realip_backup"
fi
rm -f "$realip_tmp"
if ! nginx -t 2>&1; then
    if [ -s "$backup" ]; then cp "$backup" "$site"; else rm -f "$site" "$enabled"; fi
    rm -f "$backup"
    echo 'nginx rejected the site configuration; the previous one is still active.' >&2
    exit 1
fi
rm -f "$backup"
systemctl reload nginx

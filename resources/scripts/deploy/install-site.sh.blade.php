set -euo pipefail
# Runs as root. Installs the nginx site, keeping the previous one if nginx rejects it.
site=@sh('/etc/nginx/sites-available/upentra-'.$slug.'.conf')
enabled=@sh('/etc/nginx/sites-enabled/upentra-'.$slug.'.conf')
upstream=@sh('/etc/nginx/upentra/'.$slug.'.upstream')
install -d -m 755 /etc/nginx/upentra /var/www/letsencrypt
if [ ! -f /etc/nginx/conf.d/upentra-upgrade.conf ]; then
    printf 'map $http_upgrade $connection_upgrade {\n    default upgrade;\n    %s close;\n}\n' "''" > /etc/nginx/conf.d/upentra-upgrade.conf
fi
@if (($upstreamPort ?? null) !== null)
if [ ! -s "$upstream" ]; then
    printf 'server 127.0.0.1:%s;\n' @sh((string) $upstreamPort) > "$upstream"
fi
@endif
@if (($originCertificate ?? null) !== null && ($originKey ?? null) !== null)
# Cloudflare origin certificate for free addresses (trusted by Cloudflare only). Not printed.
install -d -m 755 /etc/upentra/certs
cert_tmp=$(mktemp)
key_tmp=$(mktemp)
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
if ! nginx -t 2>&1; then
    if [ -s "$backup" ]; then cp "$backup" "$site"; else rm -f "$site" "$enabled"; fi
    rm -f "$backup"
    echo 'nginx rejected the site configuration; the previous one is still active.' >&2
    exit 1
fi
rm -f "$backup"
systemctl reload nginx

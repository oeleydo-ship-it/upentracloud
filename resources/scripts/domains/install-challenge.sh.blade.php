set -euo pipefail
# Runs as root. Serves an ownership token on port 80 for a hostname that isn't in any
# app's site yet (it is proxied through Cloudflare, so DNS can't show the server's IP).
# The path sits under /.well-known/acme-challenge/, which Cloudflare passes to the
# origin even with "Always Use HTTPS". Removed again by domains.remove-challenge.
conf=@sh('/etc/nginx/sites-enabled/upentra-challenge-'.$hostname.'.conf')
install -d -m 755 /var/www/letsencrypt/.well-known/acme-challenge
printf '%s\n' @sh($token) > @sh('/var/www/letsencrypt/.well-known/acme-challenge/upentra-'.$token)
chmod 644 @sh('/var/www/letsencrypt/.well-known/acme-challenge/upentra-'.$token)
printf 'server {\n    listen 80;\n    listen [::]:80;\n    server_name %s;\n\n    location ^~ /.well-known/acme-challenge/ {\n        root /var/www/letsencrypt;\n        default_type text/plain;\n    }\n\n    location / {\n        return 404;\n    }\n}\n' @sh($hostname) > "$conf"
if ! nginx -t 2>&1; then
    rm -f "$conf"
    echo 'nginx rejected the challenge site.' >&2
    exit 1
fi
systemctl reload nginx

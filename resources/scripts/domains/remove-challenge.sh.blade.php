set -euo pipefail
# Runs as root. Removes what domains.install-challenge added.
rm -f @sh('/etc/nginx/sites-enabled/upentra-challenge-'.$hostname.'.conf')
rm -f @sh('/var/www/letsencrypt/.well-known/acme-challenge/upentra-'.$token)
if nginx -t >/dev/null 2>&1; then systemctl reload nginx; fi

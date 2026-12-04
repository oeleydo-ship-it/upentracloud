set -euo pipefail
# Runs as root. A certificate an enabled nginx site still uses is kept: deleting it would make
# `nginx -t` fail for every site on the server. It is deleted once that site no longer uses it.
host=@sh($hostname)
for conf in /etc/nginx/sites-enabled/*; do
    if [ -e "$conf" ] && grep -qF "/etc/letsencrypt/live/$host/" "$conf"; then
        echo "Keeping the certificate for $host: nginx site ${conf##*/} still uses it."
        exit 0
    fi
done
certbot delete --cert-name @sh($hostname) --non-interactive || true

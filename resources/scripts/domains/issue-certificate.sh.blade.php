set -euo pipefail
# Runs as root. Webroot validation through the app's nginx site; Upentra's template adds
# the HTTPS server itself, so certbot never edits nginx files.
host=@sh($hostname)
install -d -m 755 /var/www/letsencrypt
@if (($email ?? null) !== null && $email !== '')
certbot certonly --webroot -w /var/www/letsencrypt -d @sh($hostname) --cert-name @sh($hostname) --non-interactive --agree-tos -m @sh($email) --keep-until-expiring --deploy-hook 'systemctl reload nginx' 2>&1
@else
certbot certonly --webroot -w /var/www/letsencrypt -d @sh($hostname) --cert-name @sh($hostname) --non-interactive --agree-tos --register-unsafely-without-email --keep-until-expiring --deploy-hook 'systemctl reload nginx' 2>&1
@endif
echo "::expires:: $(openssl x509 -enddate -noout -in "/etc/letsencrypt/live/$host/cert.pem")"

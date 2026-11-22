set -euo pipefail
certbot delete --cert-name @sh($hostname) --non-interactive || true

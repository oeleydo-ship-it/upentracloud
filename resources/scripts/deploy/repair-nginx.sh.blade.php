set -euo pipefail
# Runs as root. Removes Upentra nginx sites of apps no longer on this server (`slugs` lists the
# ones that are), points sites whose certificate is gone at a placeholder, then reloads nginx.
keep=@sh(implode("\n", $slugs))
for repair_site in /etc/nginx/sites-available/upentra-*.conf /etc/nginx/sites-enabled/upentra-*.conf; do
    if [ ! -e "$repair_site" ] && [ ! -L "$repair_site" ]; then
        continue
    fi
    repair_name=${repair_site##*/}
    repair_slug=${repair_name#upentra-}
    repair_slug=${repair_slug%.conf}
    if ! grep -qxF -- "$repair_slug" <<<"$keep"; then
        rm -f "/etc/nginx/sites-enabled/$repair_name" "/etc/nginx/sites-available/$repair_name" "/etc/nginx/upentra/$repair_slug.upstream"
        echo "Removed nginx site $repair_name: no app on this server uses it."
    fi
done
@include('scripts::deploy.heal-nginx-certificates', ['slug' => null])
if ! nginx -t 2>&1; then
    echo 'nginx still rejects the configuration (see above); nothing was reloaded.' >&2
    exit 1
fi
systemctl reload nginx
echo 'nginx configuration is valid and reloaded.'

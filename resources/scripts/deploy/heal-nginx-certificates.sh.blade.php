# One enabled site whose certificate is gone (its app or domain deleted, or the files removed
# by hand) makes `nginx -t` fail for every site on the server. Such Upentra sites are pointed
# at a self-signed placeholder instead, so one broken site can't block another app's deploy.
# The site being installed ($slug) is left alone: its own deploy reports its own problems.
# That app's next deploy or domain change writes its site with the right certificate again.
heal_own=@sh('upentra-'.($slug ?? '').'.conf')
heal_cert=/etc/upentra/certs/placeholder.pem
heal_key=/etc/upentra/certs/placeholder.key
for heal_conf in /etc/nginx/sites-enabled/upentra-*.conf; do
    if [ ! -e "$heal_conf" ] || [ "${heal_conf##*/}" = "$heal_own" ]; then
        continue
    fi
    heal_file=$(readlink -f "$heal_conf")
    heal_gone=""
    while IFS= read -r heal_path; do
        if [ -n "$heal_path" ] && [ ! -e "$heal_path" ]; then
            echo "nginx site ${heal_conf##*/} uses a certificate that no longer exists: $heal_path"
            heal_gone="$heal_gone${heal_path%/*}"$'\n'
        fi
    done < <(awk '($1 == "ssl_certificate" || $1 == "ssl_certificate_key") { p = $2; sub(/;$/, "", p); print p }' "$heal_file")
    if [ -z "$heal_gone" ]; then
        continue
    fi
    if [ ! -s "$heal_cert" ] || [ ! -s "$heal_key" ]; then
        install -d -m 755 "${heal_cert%/*}"
        openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj '/CN=upentra-placeholder' \
            -keyout "$heal_key" -out "$heal_cert" >/dev/null 2>&1
        chmod 600 "$heal_key"
    fi
    # Certificate and key are swapped together (same folder), so nginx never pairs a placeholder with a real key.
    HEAL_GONE="$heal_gone" awk -v cert="$heal_cert" -v key="$heal_key" '
        BEGIN { n = split(ENVIRON["HEAL_GONE"], dirs, "\n"); for (i = 1; i <= n; i++) if (dirs[i] != "") gone[dirs[i]] = 1 }
        ($1 == "ssl_certificate" || $1 == "ssl_certificate_key") {
            p = $2; sub(/;$/, "", p); d = p; sub(/\/[^\/]*$/, "", d)
            if (d in gone) { match($0, /^[ \t]*/); print substr($0, 1, RLENGTH) $1 " " ($1 == "ssl_certificate" ? cert : key) ";"; next }
        }
        { print }' "$heal_file" > "$heal_file.heal"
    cat "$heal_file.heal" > "$heal_file"
    rm -f "$heal_file.heal"
    echo "nginx site ${heal_conf##*/} now uses a placeholder certificate so this change can go ahead. Redeploy that app, or re-issue its certificate, to serve its real one."
done

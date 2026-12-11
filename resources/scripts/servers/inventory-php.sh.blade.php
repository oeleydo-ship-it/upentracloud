set -euo pipefail
# Read-only inventory of installed PHP binaries, PHP-FPM services, sockets, and loaded extensions.
for ver in 8.1 8.2 8.3 8.4 8.5; do
    bin="/usr/bin/php${ver}"
    if [ -x "$bin" ]; then
        full=$("$bin" -r 'echo PHP_VERSION;' 2>/dev/null || echo "$ver")
        service="php${ver}-fpm"
        sock="/run/php/php${ver}-fpm.sock"
        fpm_installed=0
        if systemctl list-unit-files "${service}.service" --no-legend 2>/dev/null | grep -q "${service}.service"; then
            fpm_installed=1
        fi
        fpm_state=$(systemctl is-active "${service}" 2>/dev/null || echo 'inactive')
        sock_exists=0
        if [ -S "$sock" ]; then sock_exists=1; fi
        exts=$("$bin" -m 2>/dev/null | grep -v '^\[' | grep -v '^$' | sort -u | paste -sd ',' -)
        echo "::php::${ver}|${full}|${service}|${fpm_installed}|${fpm_state}|${sock_exists}|${exts}"
    fi
done

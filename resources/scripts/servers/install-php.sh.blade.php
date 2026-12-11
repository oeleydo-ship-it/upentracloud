set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
ver=@sh($version)
service="php${ver}-fpm"

if ! ls /etc/apt/sources.list.d/*ondrej* >/dev/null 2>&1; then
    apt-get update -qq
    apt-get install -y -qq software-properties-common ca-certificates lsb-release apt-transport-https
    add-apt-repository -y ppa:ondrej/php
fi

apt-get update -qq
apt-get install -y -qq \
    "php${ver}-fpm" \
    "php${ver}-cli" \
    "php${ver}-mysql" \
    "php${ver}-pgsql" \
    "php${ver}-sqlite3" \
    "php${ver}-redis" \
    "php${ver}-curl" \
    "php${ver}-mbstring" \
    "php${ver}-xml" \
    "php${ver}-zip" \
    "php${ver}-bcmath" \
    "php${ver}-intl" \
    "php${ver}-gd" \
    "php${ver}-readline"

systemctl enable --now "${service}"
systemctl is-active --quiet "${service}"
if [ ! -S "/run/php/${service}.sock" ]; then
    echo "Expected PHP-FPM socket /run/php/${service}.sock was not created." >&2
    exit 1
fi
echo "Installed PHP ${ver} and started ${service}."

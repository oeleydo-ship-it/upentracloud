set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
# Runs as root before a site that uses PostgreSQL is served by this PHP version. Does nothing
# when the extension is already there. Exit codes: see PhpVersionManager.
ver=@sh($version)
bin="php${ver}"
if ! command -v "$bin" >/dev/null 2>&1; then
    echo "PHP ${ver} isn't installed on this server." >&2
    exit 89
fi
has_pgsql() { "$bin" -r 'exit(extension_loaded("pdo_pgsql") && extension_loaded("pgsql") ? 0 : 1);'; }
if ! has_pgsql; then
    echo "Installing the PostgreSQL extension for PHP ${ver}."
    apt-get update -qq || true
    apt-get install -y -qq "php${ver}-pgsql" || exit 90
    phpenmod -v "$ver" pgsql pdo_pgsql || true
    has_pgsql || exit 90
    systemctl reload-or-restart "php${ver}-fpm"
fi

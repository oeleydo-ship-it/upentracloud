set -euo pipefail
# Connects this server to Upentra: authorises the Upentra key for root, then calls home.
# Nothing else on the server is changed until provisioning starts.

if [ "$(id -u)" -ne 0 ]; then
    echo 'Run this as root, for example with sudo.' >&2
    exit 1
fi

. /etc/os-release
if [ "${ID:-}" != "ubuntu" ] || [ "${VERSION_ID:-}" != "24.04" ]; then
    echo "Upentra needs Ubuntu 24.04. This server runs ${PRETTY_NAME:-an unknown system}." >&2
    exit 1
fi

install -d -m 700 /root/.ssh
touch /root/.ssh/authorized_keys
chmod 600 /root/.ssh/authorized_keys
grep -qxF @sh($publicKey) /root/.ssh/authorized_keys || printf '%s\n' @sh($publicKey) >> /root/.ssh/authorized_keys

# Upentra manages the server as root with its key only (never a password).
if [ -d /etc/ssh/sshd_config.d ]; then
    printf 'PermitRootLogin prohibit-password\n' > /etc/ssh/sshd_config.d/00-upentra-root-key.conf
    sshd -t && systemctl reload ssh || true
fi

# Tell Upentra the key is in place. On failure, show Upentra's own message rather than
# curl's bare "The requested URL returned error".
if ! reply=$(curl -sS --fail-with-body --max-time 30 -X POST @sh($readyUrl) 2>&1); then
    echo 'The Upentra key was added, but Upentra could not be told the server is ready:' >&2
    printf '  %s\n' "$reply" >&2
    echo 'Open the server in Upentra and click "Check connection" to continue.' >&2
    exit 1
fi
echo 'Done. Upentra is connecting to this server now. You can close this terminal.'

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

# -4: the ready check compares the caller's address with the IPv4 entered in Upentra.
curl -4 -fsS -X POST @sh($readyUrl) > /dev/null
echo 'Done. Upentra is connecting to this server now. You can close this terminal.'

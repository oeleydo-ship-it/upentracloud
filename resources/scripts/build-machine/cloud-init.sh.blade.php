set -euo pipefail
{{-- First boot of a Build boost machine: toolchain matching the customer's server, then the ready marker. --}}
export DEBIAN_FRONTEND=noninteractive

{{-- Root logs in with the panel's one-off key only; an expired provider password must not block it. --}}
install -d -m 700 /root/.ssh
printf '%s\n' @sh($publicKey) >> /root/.ssh/authorized_keys
chmod 600 /root/.ssh/authorized_keys
passwd -l root || true
chage -d -1 -E -1 -M -1 root || true

apt-get update -q
apt-get install -y -q git curl ca-certificates build-essential python3 tar gzip

curl -fsSL @sh('https://deb.nodesource.com/setup_'.(int) $nodeMajor.'.x') -o /tmp/nodesource_setup.sh
bash /tmp/nodesource_setup.sh
apt-get install -y -q nodejs
corepack enable || true

install -d -m 700 /root/build
touch /var/lib/upentra-build-ready

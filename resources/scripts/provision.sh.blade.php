set -euo pipefail
# Upentra provisioning for Ubuntu 24.04. Idempotent: safe to run again after a failure.
# Every value from Upentra is shell-escaped by the renderer.

export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a
SERVER_NAME=@sh($serverName)
UPENTRA_PUBLIC_KEY=@sh($publicKey)
APT="apt-get -o DPkg::Lock::Timeout=300 -y"

mkdir -p /root/.upentra

echo '::step:: system'
cloud-init status --wait >/dev/null 2>&1 || true
hostnamectl set-hostname "$SERVER_NAME" || true
if [ "$(swapon --show | wc -l)" -eq 0 ]; then
    MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
    DISK_AVAIL_MB=$(df -BM --output=avail / | tail -1 | tr -dc '0-9')
    if [ "${MEM_MB:-4096}" -lt 2048 ] && [ "${DISK_AVAIL_MB:-0}" -gt 3072 ] && [ ! -f /swapfile ]; then
        SWAP_SIZE="1G"
        [ "${DISK_AVAIL_MB:-0}" -gt 8192 ] && SWAP_SIZE="2G"
        (fallocate -l "$SWAP_SIZE" /swapfile || dd if=/dev/zero of=/swapfile bs=1M count=1024 status=none) && \
            chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile && \
            grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab || true
    fi
fi
$APT update
$APT -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold upgrade
$APT install software-properties-common ca-certificates curl gnupg lsb-release unzip zip git acl jq

echo '::step:: packages'
$APT install nginx supervisor certbot python3-certbot-nginx fail2ban unattended-upgrades ufw
# C compiler, pkg-config and OpenSSL headers: Rust links with cc, Go uses it for cgo, npm for native modules.
$APT install build-essential pkg-config libssl-dev
systemctl enable --now nginx supervisor fail2ban
printf 'APT::Periodic::Update-Package-Lists "1";\nAPT::Periodic::Unattended-Upgrade "1";\n' > /etc/apt/apt.conf.d/20auto-upgrades

echo '::step:: php'
if ! grep -rqs ondrej/php /etc/apt/sources.list.d/; then
    add-apt-repository -y ppa:ondrej/php
    $APT update
fi
$APT install php8.4-fpm php8.4-cli php8.4-mysql php8.4-pgsql php8.4-sqlite3 php8.4-redis php8.4-curl \
    php8.4-mbstring php8.4-xml php8.4-zip php8.4-bcmath php8.4-intl php8.4-gd php8.4-readline
systemctl enable --now php8.4-fpm
if ! command -v composer >/dev/null 2>&1; then
    curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
fi

echo '::step:: mysql'
$APT install mysql-server
systemctl enable --now mysql

echo '::step:: postgresql'
$APT install postgresql postgresql-contrib
systemctl enable --now postgresql

echo '::step:: redis'
$APT install redis-server
sed -i 's/^supervised .*/supervised systemd/' /etc/redis/redis.conf
systemctl enable redis-server
systemctl restart redis-server

echo '::step:: docker'
@include('scripts::servers.docker-engine')

echo '::step:: node'
if ! command -v node >/dev/null 2>&1 || ! node -v | grep -q '^v22\.'; then
    curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
    $APT install nodejs
fi
npm install -g pnpm pm2
if ! command -v bun >/dev/null 2>&1; then
    curl -fsSL https://bun.sh/install | BUN_INSTALL=/usr/local bash
fi

echo '::step:: firewall'
# Explicit default-deny policy + allow the server's SSH port first so Upentra never locks itself out.
ufw default deny incoming
ufw default allow outgoing
ufw allow {{ (int) ($sshPort ?? 22) }}/tcp
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable

# Harden fail2ban with UFW ban action, custom SSH port protection, and Nginx auth/bot jails.
mkdir -p /etc/fail2ban/jail.d
cat > /etc/fail2ban/jail.d/upentra.local <<'JAIL'
[DEFAULT]
bantime = 1h
findtime = 10m
maxretry = 5
banaction = ufw
backend = systemd
ignoreip = 127.0.0.1/8 ::1

[sshd]
enabled = true
port = {{ (int) ($sshPort ?? 22) }}
mode = aggressive
maxretry = 5
bantime = 1h
JAIL
if [ -f /etc/fail2ban/filter.d/nginx-http-auth.conf ]; then
    cat >> /etc/fail2ban/jail.d/upentra.local <<'JAIL'

[nginx-http-auth]
enabled = true
port = http,https
logpath = /var/log/nginx/*error.log
maxretry = 5
bantime = 1h
JAIL
fi
if [ -f /etc/fail2ban/filter.d/nginx-botsearch.conf ]; then
    cat >> /etc/fail2ban/jail.d/upentra.local <<'JAIL'

[nginx-botsearch]
enabled = true
port = http,https
logpath = /var/log/nginx/*access.log
maxretry = 10
findtime = 2m
bantime = 1h
JAIL
fi
chmod 644 /etc/fail2ban/jail.d/upentra.local
systemctl restart fail2ban

echo '::step:: user'
if ! id -u upentra >/dev/null 2>&1; then
    useradd --create-home --shell /bin/bash upentra
fi
usermod -aG www-data,docker upentra
printf 'upentra ALL=(ALL) NOPASSWD:ALL\n' > /etc/sudoers.d/upentra
chmod 440 /etc/sudoers.d/upentra
chmod 711 /home/upentra
install -d -m 755 -o upentra -g upentra /home/upentra/apps
install -d -m 700 -o upentra -g upentra /home/upentra/.ssh
touch /home/upentra/.ssh/authorized_keys
grep -qxF "$UPENTRA_PUBLIC_KEY" /home/upentra/.ssh/authorized_keys || printf '%s\n' "$UPENTRA_PUBLIC_KEY" >> /home/upentra/.ssh/authorized_keys
chown upentra:upentra /home/upentra/.ssh/authorized_keys
chmod 600 /home/upentra/.ssh/authorized_keys
# pm2 brings the saved Node apps back after a reboot only through this systemd unit.
env PATH="$PATH" pm2 startup systemd -u upentra --hp /home/upentra >/dev/null

echo '::step:: toolchains'
# Go for every user in /usr/local/go; Rust (rustup) for the deploy user, who builds the apps.
go_root=/usr/local/go
if [ ! -x "$go_root/bin/go" ]; then
@include('scripts::toolchains.install-go')
fi
if [ ! -x /home/upentra/.cargo/bin/cargo ]; then
    sudo -u upentra -H bash -s <<'RUST'
set -euo pipefail
cd "$HOME"
@include('scripts::toolchains.install-rust')
RUST
fi

echo '::step:: ssh'
# sshd uses the first value it reads and drop-ins load in name order, so 00- wins
# over image defaults such as 50-cloud-init.conf that may allow passwords.
# Also neutralise any explicit PasswordAuthentication/KbdInteractiveAuthentication yes
# in /etc/ssh/sshd_config (before Include or inside Match blocks) and provider drop-ins.
mkdir -p /etc/ssh/sshd_config.d /run/sshd
for ssh_cfg in /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf; do
    [ -f "$ssh_cfg" ] || continue
    [ "$ssh_cfg" = "/etc/ssh/sshd_config.d/00-upentra.conf" ] && continue
    sed -i -E 's/^[[:space:]]*PasswordAuthentication[[:space:]]+yes/PasswordAuthentication no/Ig' "$ssh_cfg"
    sed -i -E 's/^[[:space:]]*KbdInteractiveAuthentication[[:space:]]+yes/KbdInteractiveAuthentication no/Ig' "$ssh_cfg"
    sed -i -E 's/^[[:space:]]*ChallengeResponseAuthentication[[:space:]]+yes/ChallengeResponseAuthentication no/Ig' "$ssh_cfg"
done
if ! grep -Eq '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\.d/\*\.conf' /etc/ssh/sshd_config; then
    sed -i '1i Include /etc/ssh/sshd_config.d/*.conf' /etc/ssh/sshd_config
fi
cat > /etc/ssh/sshd_config.d/00-upentra.conf <<'CONF'
PasswordAuthentication no
KbdInteractiveAuthentication no
ChallengeResponseAuthentication no
PermitRootLogin prohibit-password
CONF
sshd -t
systemctl reload ssh || systemctl restart ssh
# Capture sshd -T into a variable before grep -q so set -o pipefail never trips on SIGPIPE.
SSHD_EFFECTIVE=$(sshd -T)
if ! grep -qi '^passwordauthentication no' <<<"$SSHD_EFFECTIVE"; then
    echo 'Password logins are still enabled by another SSH setting. Remove it and retry.' >&2
    exit 1
fi

date -u +%Y-%m-%dT%H:%M:%SZ > /root/.upentra/provisioned
echo '::step:: done'

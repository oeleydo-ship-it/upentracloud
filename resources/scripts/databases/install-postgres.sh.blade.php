set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
# Safe to re-run: apt skips installed packages and enabling a running service is a no-op.
apt-get update -q
apt-get install -y -q postgresql postgresql-contrib
systemctl enable --now postgresql
psql --version

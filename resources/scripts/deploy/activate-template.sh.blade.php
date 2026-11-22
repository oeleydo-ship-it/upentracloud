set -euo pipefail
# One compose project per app across releases: containers are replaced in place and
# the named volumes (databases, uploads) are kept. Never two copies at once.
cd @sh($release)
docker compose -p @sh($slug) pull
docker compose -p @sh($slug) up -d --remove-orphans

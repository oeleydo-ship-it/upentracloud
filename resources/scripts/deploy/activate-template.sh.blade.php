set -euo pipefail
# One compose project per app across releases: containers are replaced in place and
# the named volumes (databases, uploads) are kept. Never two copies at once.
cd @sh($release)

# Registries (ghcr.io, Docker Hub) sometimes drop a download mid-way ("connection reset by
# peer", often over IPv6). Layers that finished are kept, so each retry picks up where the
# last one stopped. --quiet keeps the deploy log readable; errors are still printed.
attempt=1
until docker compose -p @sh($project) pull --quiet; do
    if [ "$attempt" -ge 5 ]; then
        echo "Could not download the app's images after $attempt tries. The registry or the server's network may be down; try deploying again in a few minutes." >&2
        exit 1
    fi
    wait_for=$((attempt * 10))
    echo "Image download failed (try $attempt of 5). Retrying in ${wait_for}s…" >&2
    sleep "$wait_for"
    attempt=$((attempt + 1))
done

docker compose -p @sh($project) up -d --remove-orphans

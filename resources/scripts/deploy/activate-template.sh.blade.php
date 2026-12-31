set -euo pipefail
# One compose project per app across releases: containers are replaced in place and
# the named volumes (databases, uploads) are kept. Never two copies at once.
cd @sh($release)
docker compose -p @sh($project) config --quiet

# Registries (ghcr.io, Docker Hub) sometimes drop a download mid-way ("connection reset by
# peer", often over IPv6). Layers that finished are kept, so each retry picks up where the
# last one stopped. --quiet keeps the deploy log readable; errors are still printed.
attempt=1
until pull_output=$(docker compose -p @sh($project) pull --quiet 2>&1); do
    printf '%s\n' "$pull_output" >&2
    case "${pull_output,,}" in
        *"unauthorized"*|*"authentication required"*|*"pull access denied"*|*"denied: requested access"*)
            echo "The registry refused access. Check image visibility and registry credentials on this server." >&2
            exit 1 ;;
        *"manifest unknown"*|*"no matching manifest"*|*"manifest for "*" not found"*)
            echo "The image tag or server architecture is unavailable. Check the template's pinned images." >&2
            exit 1 ;;
    esac
    if [ "$attempt" -ge 5 ]; then
        echo "Could not download the app's images after $attempt tries. The registry or the server's network may be down; try deploying again in a few minutes." >&2
        exit 1
    fi
    wait_for=$((attempt * 10))
    echo "Image download failed (try $attempt of 5). Retrying in ${wait_for}s…" >&2
    sleep "$wait_for"
    attempt=$((attempt + 1))
done

if ! docker compose -p @sh($project) up -d --remove-orphans; then
    echo "Container startup failed. Check service health, exit codes and available server resources." >&2
    docker compose -p @sh($project) ps --all || true
    exit 1
fi

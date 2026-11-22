set -euo pipefail
name=@sh($slug.'-'.$color)
@if ($stopMode === 'node')
pm2 delete "$name" >/dev/null 2>&1 || true
pm2 save --force >/dev/null
@elseif ($stopMode === 'docker')
docker compose -p "$name" down --remove-orphans >/dev/null 2>&1 || true
docker rm -f "$name" >/dev/null 2>&1 || true
@else
echo 'Nothing to stop.'
@endif

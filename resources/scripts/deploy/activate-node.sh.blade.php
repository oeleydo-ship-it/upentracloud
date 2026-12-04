set -euo pipefail
@include('scripts::deploy.use-node')
name=@sh($slug.'-'.$color)
pm2 delete "$name" >/dev/null 2>&1 || true
PORT=@sh((string) $port) NODE_ENV=production pm2 start @sh($packageManager) --name @sh($slug.'-'.$color) --cwd @sh($release) --interpreter none --update-env --time -- run start
pm2 save --force >/dev/null

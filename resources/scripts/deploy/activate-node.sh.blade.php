set -euo pipefail
@include('scripts::deploy.pm2-startup')
@include('scripts::deploy.use-node')
@include('scripts::deploy.app-env')
name=@sh($slug.'-'.$color)
pm2 delete "$name" >/dev/null 2>&1 || true
@if (($startCommand ?? null) !== null)
{{-- The app's own start command (Settings); exec so pm2 signals the server, not a shell. --}}
PORT=@sh((string) $port) NODE_ENV=production node -e "$app_env_js" -- @sh($appPath.'/shared/.env.json') pm2 start bash --name @sh($slug.'-'.$color) --cwd @sh($release) --interpreter none --update-env --time -- -c @sh('exec '.$startCommand)
@else
PORT=@sh((string) $port) NODE_ENV=production node -e "$app_env_js" -- @sh($appPath.'/shared/.env.json') pm2 start @sh($packageManager) --name @sh($slug.'-'.$color) --cwd @sh($release) --interpreter none --update-env --time -- run start
@endif
pm2 save --force >/dev/null

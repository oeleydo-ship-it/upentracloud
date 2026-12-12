set -euo pipefail
@include('scripts::deploy.pm2-startup')
@include('scripts::deploy.app-env')
cd @sh($release)
name=@sh($slug.'-'.$color)
pm2 delete "$name" >/dev/null 2>&1 || true
{{-- pm2 keeps the binary running on its own port and starts it again if it stops. --}}
@if (($startCommand ?? null) !== null)
{{-- The app's own start command (Settings); exec so pm2 signals the server, not a shell. --}}
PORT=@sh((string) $port) node -e "$app_env_js" -- @sh($appPath.'/shared/.env.json') pm2 start bash --name @sh($slug.'-'.$color) --cwd @sh($release) --interpreter none --update-env --time -- -c @sh('exec '.$startCommand)
@else
if [ ! -x .upentra/app ]; then
    echo "This release has no program to start at .upentra/app. Set a Start command in the app's Settings, then deploy again." >&2
    exit 1
fi
PORT=@sh((string) $port) node -e "$app_env_js" -- @sh($appPath.'/shared/.env.json') pm2 start @sh($release.'/.upentra/app') --name @sh($slug.'-'.$color) --cwd @sh($release) --interpreter none --update-env --time
@endif
pm2 save --force >/dev/null

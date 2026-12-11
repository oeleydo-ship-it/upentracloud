set -uo pipefail
# ::service-status:: Read-only: runs as root, prints one ::status:: line per enabled service.
release=$(readlink -f @sh($current) 2>/dev/null || true)
PHP_BIN=@sh($phpBin)
as_app() { (cd "$release" && sudo -u upentra -H "$@" </dev/null 2>/dev/null); }
if [ -z "$release" ] || [ ! -f "$release/artisan" ]; then
    echo "::status:: all no_release"
    exit 0
fi
@foreach ($services as $service => $check)
@if ($service === 'queue')
if [ -z @sh($check['program'] ?? '') ]; then echo "::status:: queue no_worker"
elif ! supervisorctl status @sh(($check['program'] ?? '').':*') 2>/dev/null | grep -q RUNNING; then echo "::status:: queue stopped"
else echo "::status:: queue running"; fi
@elseif ($service === 'horizon')
if [ ! -d "$release/vendor/laravel/horizon" ]; then echo "::status:: horizon not_installed"
elif ! as_app "$PHP_BIN" artisan route:list --path=horizon | grep -q horizon; then echo "::status:: horizon no_route"
elif [ ! -f @sh($check['htpasswd']) ]; then echo "::status:: horizon no_login"
elif [ -z @sh($check['program'] ?? '') ]; then echo "::status:: horizon no_worker"
elif ! supervisorctl status @sh(($check['program'] ?? '').':*') 2>/dev/null | grep -q RUNNING; then echo "::status:: horizon stopped"
elif ! as_app "$PHP_BIN" artisan horizon:status | grep -qi 'is running'; then echo "::status:: horizon inactive"
else echo "::status:: horizon running"; fi
@elseif ($service === 'reverb')
if [ ! -d "$release/vendor/laravel/reverb" ]; then echo "::status:: reverb not_installed"
elif [ -z @sh($check['program'] ?? '') ]; then echo "::status:: reverb no_worker"
elif ! supervisorctl status @sh(($check['program'] ?? '').':*') 2>/dev/null | grep -q RUNNING; then echo "::status:: reverb stopped"
elif ! curl -s -o /dev/null --max-time 5 @sh('http://127.0.0.1:'.$check['port'].'/'); then echo "::status:: reverb not_listening"
else echo "::status:: reverb running"; fi
@endif
@endforeach
exit 0

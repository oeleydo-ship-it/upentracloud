set -euo pipefail
{{-- Runs as upentra in the live release: installs a Composer package (Horizon, Reverb, a plugin)
     the same way a deploy does. As root, Composer would skip its scripts, so package:discover
     would never register the package's provider and routes. --}}
umask 002
cd @sh($current)
PHP_BIN=@sh($phpBin)
COMPOSER_BIN=$(command -v composer)
@if (($package ?? null) !== null)
if [ ! -d @sh('vendor/'.$package) ]; then
    "$PHP_BIN" "$COMPOSER_BIN" require @sh($package) --no-interaction --update-no-dev
fi
@endif
"$PHP_BIN" artisan package:discover --no-interaction
@if (($postInstall ?? '') !== '')
{!! $postInstall !!}
@endif
"$PHP_BIN" artisan optimize:clear >/dev/null
"$PHP_BIN" artisan optimize
{{-- Running processes still hold the old code and config; Supervisor starts them again. --}}
@if (in_array('queue', $restart ?? [], true))
"$PHP_BIN" artisan queue:restart || true
@endif
@if (in_array('horizon', $restart ?? [], true))
"$PHP_BIN" artisan horizon:terminate || true
@endif
@if (in_array('reverb', $restart ?? [], true))
"$PHP_BIN" artisan reverb:restart || true
@endif

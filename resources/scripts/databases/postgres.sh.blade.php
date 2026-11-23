set -euo pipefail
# Each chunk is base64-encoded SQL piped to psql as the postgres superuser, optionally
# connected to one database. Nothing is passed on psql's command line but the name.
cd /tmp
@foreach ($chunks as $chunk)
@if ($chunk['database'] === null)
printf '%s' @sh($chunk['sql']) | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -X -q
@else
printf '%s' @sh($chunk['sql']) | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -X -q -d @sh($chunk['database'])
@endif
@endforeach
echo "Done."

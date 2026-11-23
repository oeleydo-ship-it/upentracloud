set -euo pipefail
@if ($action === 'start')
supervisorctl start @sh($program . ':*')
@elseif ($action === 'stop')
supervisorctl stop @sh($program . ':*')
@else
supervisorctl restart @sh($program . ':*')
@endif

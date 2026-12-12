set -euo pipefail
@include('scripts::servers.docker-engine')
echo "Installed $(docker --version)."

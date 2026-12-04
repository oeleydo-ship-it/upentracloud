set -euo pipefail
cd @sh($release)
@include('scripts::deploy.use-node')
{{-- As the build has: package binaries on the PATH and a production NODE_ENV. --}}
export PATH="$PWD/node_modules/.bin:$PATH"
export NODE_ENV=production
@include('scripts::deploy.run-post-deploy')

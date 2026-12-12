set -euo pipefail
cd @sh($release)
@include('scripts::deploy.use-node')
@if (($toolchain ?? null) !== null)
{{-- Rust and Go apps: their toolchain on the PATH, as the build had it. --}}
@include('scripts::deploy.use-toolchain')
@else
{{-- As the build has: package binaries on the PATH and a production NODE_ENV. --}}
export PATH="$PWD/node_modules/.bin:$PATH"
export NODE_ENV=production
@endif
@include('scripts::deploy.run-post-deploy')

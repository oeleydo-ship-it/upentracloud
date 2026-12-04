set -euo pipefail
cd @sh($release)
@include('scripts::deploy.use-node')
@if (($buildCommand ?? null) !== null)
{{-- The app's own build command (Settings), with package binaries such as turbo on the PATH, as `npm run` has. --}}
export PATH="$PWD/node_modules/.bin:$PATH"
echo "Running the build command from the app's settings."
NODE_ENV=production bash -eo pipefail -c @sh($buildCommand)
@else
if [ -f package.json ] && node -e 'process.exit(require("./package.json").scripts?.build ? 0 : 1)'; then
    NODE_ENV=production @sh($packageManager) run build
else
    echo 'No build script, nothing to build.'
fi
@endif

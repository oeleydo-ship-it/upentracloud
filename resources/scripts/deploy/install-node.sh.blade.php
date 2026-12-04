set -euo pipefail
cd @sh($release)
ln -sfn @sh($appPath.'/shared/.env.node') .env
@include('scripts::deploy.use-node')
@switch ($packageManager)
@case('pnpm')
pnpm install --frozen-lockfile
@break
@case('yarn')
yarn install --frozen-lockfile
@break
@case('bun')
bun install --frozen-lockfile
@break
@default
npm_install() {
    if [ -f package-lock.json ] || [ -f npm-shrinkwrap.json ]; then
        npm ci "$@"
    else
        npm install --no-audit --no-fund "$@"
    fi
}

npm_log=$(mktemp)
trap 'rm -f "$npm_log"' EXIT
npm_status=0
npm_install 2>&1 | tee "$npm_log" || npm_status=$?
if [ "$npm_status" -ne 0 ]; then
    if grep -qE 'ERESOLVE|Conflicting peer dependency' "$npm_log"; then
        rm -f "$npm_log"
        echo 'npm peer dependency conflict detected (ERESOLVE); retrying with --legacy-peer-deps...'
        npm_install --legacy-peer-deps
    else
        rm -f "$npm_log"
        exit "$npm_status"
    fi
else
    rm -f "$npm_log"
fi
@endswitch

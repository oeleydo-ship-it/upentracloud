set -euo pipefail
cd @sh($release)
ln -sfn @sh($appPath.'/shared/.env.node') .env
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
if [ -f package-lock.json ] || [ -f npm-shrinkwrap.json ]; then npm ci; else npm install --no-audit --no-fund; fi
@endswitch

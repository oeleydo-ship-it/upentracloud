set -euo pipefail
cd @sh($release)
if [ -f package.json ] && node -e 'process.exit(require("./package.json").scripts?.build ? 0 : 1)'; then
    NODE_ENV=production @sh($packageManager) run build
else
    echo 'No build script, nothing to build.'
fi

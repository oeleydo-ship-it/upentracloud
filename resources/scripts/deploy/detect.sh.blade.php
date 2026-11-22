set -euo pipefail
cd @sh($release)
echo "::files:: $(ls -A1 | base64 -w0)"
if [ -f package.json ]; then
    echo "::package:: $(head -c 200000 package.json | base64 -w0)"
fi

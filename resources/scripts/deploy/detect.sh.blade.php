set -euo pipefail
cd @sh($release)
echo "::files:: $(ls -A1 | base64 -w0)"
if [ -f package.json ]; then
    echo "::package:: $(head -c 200000 package.json | base64 -w0)"
fi
for version_file in .nvmrc .node-version; do
    if [ -f "$version_file" ]; then
        echo "::nodeversion:: $(head -c 100 "$version_file" | base64 -w0)"
        break
    fi
done
if [ -f .env.example ]; then
    echo "::envexample:: $(head -c 65536 .env.example | base64 -w0)"
fi

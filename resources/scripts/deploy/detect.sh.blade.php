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
{{-- The server's own facts, so a build machine can match them (Build boost). Never fails the step. --}}
if [ -r /etc/os-release ]; then
    echo "::osversion:: $(. /etc/os-release && echo "${VERSION_ID:-}")"
fi
echo "::arch:: $(uname -m 2>/dev/null || true)"
if command -v node >/dev/null 2>&1; then
    echo "::servernode:: $(node -v 2>/dev/null | sed -E 's/^v([0-9]+).*/\1/' || true)"
fi
pm_versions=""
for pm in pnpm yarn bun; do
    if command -v "$pm" >/dev/null 2>&1; then
        pm_versions="${pm_versions}${pm} $("$pm" -v 2>/dev/null | head -1 || true)
"
    fi
done
echo "::pm:: $(printf '%s' "$pm_versions" | base64 -w0)"

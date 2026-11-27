set -euo pipefail
cd @sh($release)
name=@sh($slug.'-'.$color)
port=@sh((string) $port)
compose=''
for file in compose.yaml compose.yml docker-compose.yml docker-compose.yaml; do
    if [ -f "$file" ]; then compose="$file"; break; fi
done
if [ -n "$compose" ]; then
    # Blue and green run side by side, so a fixed host port would collide on the next deploy.
    if ! grep -Eq '\$\{?PORT\}?:' "$compose"; then
        echo "$compose must publish the web port as \"\${PORT}:<container port>\" (for example \"127.0.0.1:\${PORT}:3000\"), not a fixed port."
        exit 3
    fi
    PORT="$port" docker compose -p "$name" --env-file @sh($appPath.'/shared/.env.compose') up -d --build --remove-orphans
else
    docker build -t "upentra/$name:latest" .
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker run -d --name "$name" --restart unless-stopped --add-host=host.docker.internal:host-gateway --env-file @sh($appPath.'/shared/.env.docker') \
        -e PORT=3000 -p "127.0.0.1:$port:3000" "upentra/$name:latest"
fi

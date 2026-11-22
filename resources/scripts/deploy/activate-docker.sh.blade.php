set -euo pipefail
cd @sh($release)
name=@sh($slug.'-'.$color)
port=@sh((string) $port)
if [ -f compose.yaml ] || [ -f compose.yml ] || [ -f docker-compose.yml ] || [ -f docker-compose.yaml ]; then
    PORT="$port" docker compose -p "$name" up -d --build --remove-orphans
else
    docker build -t "upentra/$name:latest" .
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker run -d --name "$name" --restart unless-stopped --env-file @sh($appPath.'/shared/.env') \
        -e PORT=3000 -p "127.0.0.1:$port:3000" "upentra/$name:latest"
fi

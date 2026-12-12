set -euo pipefail
if ! command -v docker >/dev/null 2>&1; then
    echo "Docker isn't installed on this server. Install it from the server's Docker tab, then deploy again." >&2
    exit {{ \App\Domains\Deployments\Pipeline\Stages\ActivateStage::DOCKER_MISSING_EXIT }}
fi
cd @sh($release)
name=@sh($slug.'-'.$color)
port=@sh((string) $port)
container_port=@sh((string) (int) ($containerPort ?? 3000))
@if (($dockerfile ?? null) !== null)
{{-- A Go or Rust service: one Dockerfile (a multi-stage build that compiles the binary), its folder as the build context. --}}
dockerfile=@sh($dockerfile)
if [ ! -f "$dockerfile" ]; then
    echo "There's no $dockerfile in the repository. Set the Dockerfile path in the app's Settings, then deploy again." >&2
    exit {{ \App\Domains\Deployments\Pipeline\Stages\ActivateStage::DOCKERFILE_MISSING_EXIT }}
fi
docker build -f "$dockerfile" -t "upentra/$name:latest" "$(dirname "$dockerfile")"
docker rm -f "$name" >/dev/null 2>&1 || true
docker run -d --name "$name" --restart unless-stopped --add-host=host.docker.internal:host-gateway --env-file @sh($appPath.'/shared/.env.docker') \
    -e PORT="$container_port" -p "127.0.0.1:$port:$container_port" "upentra/$name:latest"
@else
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
        -e PORT="$container_port" -p "127.0.0.1:$port:$container_port" "upentra/$name:latest"
fi
@endif

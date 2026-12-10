set -uo pipefail
# Runs a fixed list of WP-CLI commands against one WordPress app, in a throwaway container
# that shares the site's files and network. It never gets the Docker socket, runs as www-data
# with no capabilities, and is limited in memory, CPU and processes. The database settings
# go from the site's container to a private temp file here; they never leave the server.

cid=$(docker ps --filter @sh('label=com.docker.compose.project='.$project) --filter label=com.docker.compose.service=wordpress -q | head -n1)
if [ -z "$cid" ]; then
    echo '##UPENTRA_NOT_RUNNING'
    exit 0
fi

envf=$(mktemp)
out=$(mktemp)
trap 'rm -f "$envf" "$out"' EXIT
chmod 600 "$envf" "$out"
docker inspect -f '@{{range .Config.Env}}@{{println .}}@{{end}}' "$cid" | grep '^WORDPRESS_' > "$envf" || true

wpcli() {
    docker run --rm \
        --network "container:$cid" --volumes-from "$cid" \
        --user 33:33 --cap-drop ALL --security-opt no-new-privileges \
        --memory 256m --cpus 0.5 --pids-limit 128 \
        --tmpfs /tmp:rw,size=64m \
        --env-file "$envf" -e WP_CLI_CACHE_DIR=/tmp/wp-cli -e PAGER=cat \
        -w /var/www/html \
        @sh($image) "$@"
}

@foreach ($commands as $i => $args)
echo '##UPENTRA_CMD {{ (int) $i }}'
wpcli @foreach ($args as $arg)@sh($arg) @endforeach > "$out" 2>&1
code=$?
head -c {{ (int) $limit }} "$out"
echo
echo "##UPENTRA_EXIT {{ (int) $i }} $code"
@endforeach
@if ($port !== null)
echo "##UPENTRA_HTTP $(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1:{{ (int) $port }}/ 2>/dev/null)"
@endif

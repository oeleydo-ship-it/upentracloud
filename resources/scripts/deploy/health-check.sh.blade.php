set -euo pipefail
url=@sh($url)
@if ($hostHeader !== null)
host_args=(-H "Host: "@sh($hostHeader))
@else
host_args=()
@endif
# pm2 and container cold starts can take a while: wait up to 60 s for anything to answer.
for wait in $(seq 1 30); do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 2 "${host_args[@]}" "$url" || true)
    if [ "$code" != "000" ]; then break; fi
    if [ "$wait" -eq 1 ]; then echo 'Waiting for the app to start...'; fi
    sleep 2
done
code=000
for attempt in 1 2 3; do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "${host_args[@]}" "$url" || true)
    echo "::http:: $code"
    case "$code" in
        2??|3??) exit 0 ;;
    esac
    if [ "$attempt" -lt 3 ]; then sleep $((attempt * 2)); fi
done
@if (($pm2Name ?? null) !== null)
# Show why the process never answered: a crash, a missing start script, the wrong port.
echo '--- pm2 process '@sh($pm2Name)' ---'
pm2 describe @sh($pm2Name) 2>&1 | grep -E 'status|restarts|script args|exec cwd' || true
pm2 logs @sh($pm2Name) --lines 40 --nostream --raw 2>&1 || true
@endif
exit 1

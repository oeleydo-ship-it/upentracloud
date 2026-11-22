set -euo pipefail
url=@sh($url)
@if ($hostHeader !== null)
host_args=(-H "Host: "@sh($hostHeader))
@else
host_args=()
@endif
code=000
for attempt in 1 2 3; do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "${host_args[@]}" "$url" || true)
    echo "::http:: $code"
    case "$code" in
        2??|3??) exit 0 ;;
    esac
    if [ "$attempt" -lt 3 ]; then sleep $((attempt * 2)); fi
done
exit 1

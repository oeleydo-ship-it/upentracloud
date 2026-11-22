set -euo pipefail
echo '::ready:: waiting for the app to answer'
url=@sh($url)
limit=@sh((string) $timeout)
deadline=$(( $(date +%s) + limit ))
code=000
while [ "$(date +%s)" -lt "$deadline" ]; do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$url" || true)
    case "$code" in
        2??|3??|401|403) echo "::http:: $code"; exit 0 ;;
    esac
    sleep 5
done
echo "::http:: $code"
cd @sh($release)
docker compose -p @sh($project) ps || true
docker compose -p @sh($project) logs --tail 100 --no-color || true
exit 1

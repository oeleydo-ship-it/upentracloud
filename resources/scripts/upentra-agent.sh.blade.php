set -euo pipefail
# Upentra metrics agent. Reads /proc and posts one JSON sample. Run by upentra-agent.timer.
[ -r /etc/upentra/agent-auth.header ] || { echo 'Missing /etc/upentra/agent-auth.header' >&2; exit 1; }
: "${UPENTRA_URL:?UPENTRA_URL is not set}"

read -r _ u1 n1 s1 i1 w1 q1 sq1 st1 _ < /proc/stat
sleep 1
read -r _ u2 n2 s2 i2 w2 q2 sq2 st2 _ < /proc/stat
busy=$(( (u2 + n2 + s2 + q2 + sq2 + st2) - (u1 + n1 + s1 + q1 + sq1 + st1) ))
idle=$(( (i2 + w2) - (i1 + w1) ))
cpu=$(awk -v b="$busy" -v i="$idle" 'BEGIN { t = b + i; printf "%.2f", (t > 0 ? b * 100 / t : 0) }')

load1=$(cut -d' ' -f1 /proc/loadavg)
mem_total=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
mem_available=$(awk '/^MemAvailable:/ { print int($2 / 1024) }' /proc/meminfo)
mem_used=$(( mem_total - mem_available ))
read -r disk_total disk_used < <(df -B1 --output=size,used / | awk 'NR == 2 { printf "%.2f %.2f", $1 / 1073741824, $2 / 1073741824 }')
read -r net_rx net_tx < <(awk -F'[: ]+' 'NR > 2 && $2 != "lo" { rx += $3; tx += $11 } END { printf "%d %d", rx, tx }' /proc/net/dev)
recorded_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)

# Service states for the server page. A unit that isn't installed reports "inactive".
services=''
for unit in nginx php8.4-fpm mysql redis-server supervisor postgresql; do
    state=$(systemctl is-active "$unit" 2>/dev/null || true)
    case "$state" in active | inactive | failed) ;; *) state=unknown ;; esac
    services="${services}${services:+,}\"${unit}\":\"${state}\""
done

payload=$(printf '{"recorded_at":"%s","cpu_percent":%s,"load1":%s,"memory_used_mb":%d,"memory_total_mb":%d,"disk_used_gb":%s,"disk_total_gb":%s,"net_rx_bytes":%d,"net_tx_bytes":%d,"services":{%s}}' \
    "$recorded_at" "$cpu" "$load1" "$mem_used" "$mem_total" "$disk_used" "$disk_total" "$net_rx" "$net_tx" "$services")

curl -fsS -m 10 -X POST \
    -H @/etc/upentra/agent-auth.header \
    -H 'Content-Type: application/json' \
    -H 'Accept: application/json' \
    --data "$payload" \
    "${UPENTRA_URL}" > /dev/null

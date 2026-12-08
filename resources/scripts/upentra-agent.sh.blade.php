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

read -r load1 load5 load15 procs_field _ < /proc/loadavg
processes=${procs_field#*/}
uptime_seconds=$(cut -d. -f1 /proc/uptime)
cpu_cores=$(nproc 2>/dev/null || echo 1)
swap_total=$(awk '/^SwapTotal:/ { print int($2 / 1024) }' /proc/meminfo)
swap_free=$(awk '/^SwapFree:/ { print int($2 / 1024) }' /proc/meminfo)
swap_used=$(( swap_total - swap_free ))
# Cumulative bytes read/written by whole disks (not partitions); the panel turns them into rates.
read -r disk_read disk_write < <(awk '$3 ~ /^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|nvme[0-9]+n[0-9]+)$/ { r += $6; w += $10 } END { printf "%d %d\n", r * 512, w * 512 }' /proc/diskstats)
# JSON-safe strings: drop quotes, backslashes and control characters.
clean() { printf '%s' "$1" | tr -d '"\\[:cntrl:]' | cut -c1-120; }
os_name=$(clean "$( (. /etc/os-release 2>/dev/null && printf '%s' "${PRETTY_NAME:-}") || true)")
kernel=$(clean "$(uname -r)")
partitions=$(df -B1 --output=target,size,used -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs 2>/dev/null \
    | awk 'NR > 1 && $1 !~ /["\\]/ && n < 20 { printf "%s{\"mount\":\"%s\",\"total_gb\":%.2f,\"used_gb\":%.2f}", (n++ ? "," : ""), $1, $2 / 1073741824, $3 / 1073741824 }')
mem_total=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
mem_available=$(awk '/^MemAvailable:/ { print int($2 / 1024) }' /proc/meminfo)
mem_used=$(( mem_total - mem_available ))
read -r disk_total disk_used < <(df -B1 --output=size,used / | awk 'NR == 2 { printf "%.2f %.2f\n", $1 / 1073741824, $2 / 1073741824 }')
read -r net_rx net_tx < <(awk -F'[: ]+' 'NR > 2 && $2 != "lo" { rx += $3; tx += $11 } END { printf "%d %d\n", rx, tx }' /proc/net/dev)
recorded_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)

# Service states for the server page. A unit that isn't installed reports "inactive".
services=''
for unit in nginx php8.4-fpm mysql redis-server supervisor postgresql; do
    state=$(systemctl is-active "$unit" 2>/dev/null || true)
    case "$state" in active | inactive | failed) ;; *) state=unknown ;; esac
    services="${services}${services:+,}\"${unit}\":\"${state}\""
done

# The ports sshd listens on, so Upentra notices when SSH moves to another port.
ssh_ports=$(sshd -T 2>/dev/null | awk '$1 == "port" && $2 ~ /^[0-9]+$/ && n < 8 { printf "%s%s", (n++ ? "," : ""), $2 }' || true)

payload=$(printf '{"recorded_at":"%s","cpu_percent":%s,"load1":%s,"load5":%s,"load15":%s,"memory_used_mb":%d,"memory_total_mb":%d,"swap_used_mb":%d,"swap_total_mb":%d,"disk_used_gb":%s,"disk_total_gb":%s,"disk_read_bytes":%d,"disk_write_bytes":%d,"net_rx_bytes":%d,"net_tx_bytes":%d,"processes":%d,"uptime_seconds":%d,"cpu_cores":%d,"os_name":"%s","kernel":"%s","partitions":[%s],"services":{%s},"ssh_ports":[%s]}' \
    "$recorded_at" "$cpu" "$load1" "$load5" "$load15" "$mem_used" "$mem_total" "$swap_used" "$swap_total" "$disk_used" "$disk_total" "$disk_read" "$disk_write" "$net_rx" "$net_tx" "$processes" "$uptime_seconds" "$cpu_cores" "$os_name" "$kernel" "$partitions" "$services" "$ssh_ports")

curl -fsS -m 10 -X POST \
    -H @/etc/upentra/agent-auth.header \
    -H 'Content-Type: application/json' \
    -H 'Accept: application/json' \
    --data "$payload" \
    "${UPENTRA_URL}" > /dev/null

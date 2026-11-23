set -euo pipefail
# Upentra owns only the lines between its markers in the upentra crontab. The block is
# re-rendered in full from the panel on every change; every other line is kept.
block=$(printf '%s' @sh($block) | base64 -d)
current=$(mktemp)
next=$(mktemp)
trap 'rm -f "$current" "$next"' EXIT
crontab -u upentra -l > "$current" 2>/dev/null || true
awk '/^# BEGIN UPENTRA$/ { skip = 1; next } /^# END UPENTRA$/ { skip = 0; next } !skip' "$current" > "$next"
if [ -n "$block" ]; then
    printf '%s\n' "$block" >> "$next"
fi
crontab -u upentra "$next"
echo "Crontab updated."

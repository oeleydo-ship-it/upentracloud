set -euo pipefail
file=@sh('/etc/nginx/upentra/'.$slug.'.upstream')
sudo install -d -m 755 /etc/nginx/upentra
backup=$(mktemp)
if [ -f "$file" ]; then sudo cp "$file" "$backup"; fi
printf '%s\n' @sh('server 127.0.0.1:'.(int) $upstreamPort.';') | sudo tee "$file.next" >/dev/null
sudo mv -f "$file.next" "$file"
if ! sudo nginx -t 2>&1; then
    if [ -s "$backup" ]; then sudo cp "$backup" "$file"; else sudo rm -f "$file"; fi
    rm -f "$backup"
    echo 'nginx rejected the new upstream; the previous one is still active.' >&2
    exit 1
fi
rm -f "$backup"
sudo systemctl reload nginx

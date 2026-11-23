set -euo pipefail
# One Supervisor program file per worker, re-rendered in full from the panel. Files of
# deleted workers are removed; other programs in the folder are never touched.
conf=@sh($confDir)
install -d -o upentra -g upentra -m 750 /home/upentra/.upentra/workers
@foreach ($files as $name => $content)
printf '%s' @sh($content) | base64 -d > "$conf/"@sh($name . '.tmp')
mv "$conf/"@sh($name . '.tmp') "$conf/"@sh($name)
@endforeach
keep=@sh($keep)
for file in "$conf"/upentra-worker-*.conf; do
    [ -e "$file" ] || continue
    case "$keep" in
        *" $(basename "$file") "*) ;;
        *) rm -f "$file" ;;
    esac
done
supervisorctl reread
supervisorctl update
echo "Workers updated."

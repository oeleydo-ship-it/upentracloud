{{-- Installs the latest stable Go into $go_root from go.dev, checked against the sha256 go.dev publishes. --}}
case "$(uname -m)" in
    x86_64) go_arch=amd64 ;;
    aarch64 | arm64) go_arch=arm64 ;;
    *) echo "Go isn't available for $(uname -m)." >&2; exit 1 ;;
esac
echo 'Installing Go...'
go_tmp=$(mktemp -d)
curl -fsSL --retry 3 --proto '=https' 'https://go.dev/dl/?mode=json' -o "$go_tmp/releases.json"
go_line=$(jq -r --arg arch "$go_arch" 'map(select(.stable)) | .[0].files[] | select(.os == "linux" and .arch == $arch and .kind == "archive") | "\(.filename) \(.sha256)"' "$go_tmp/releases.json" | head -n 1 || true)
go_file=${go_line%% *}
go_sha=${go_line#* }
if [ -z "$go_line" ] || ! [[ "$go_file" =~ ^go[0-9.]+\.linux-[a-z0-9]+\.tar\.gz$ ]]; then
    rm -rf "$go_tmp"
    echo "Couldn't find a Go release for this server on go.dev." >&2
    exit 1
fi
curl -fsSL --retry 3 --proto '=https' "https://go.dev/dl/$go_file" -o "$go_tmp/$go_file"
if ! printf '%s  %s\n' "$go_sha" "$go_tmp/$go_file" | sha256sum -c --status -; then
    rm -rf "$go_tmp"
    echo "The Go download didn't match its checksum." >&2
    exit 1
fi
tar -xzf "$go_tmp/$go_file" -C "$go_tmp"
mkdir -p "$(dirname "$go_root")"
{{-- Another deploy may have installed it meanwhile; theirs is just as good. --}}
mv -T "$go_tmp/go" "$go_root" 2>/dev/null || true
rm -rf "$go_tmp"

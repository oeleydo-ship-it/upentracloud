@if (($nodeMajor ?? null) !== null)
{{-- The repository asks for a Node major the server doesn't have: install it for the upentra user from nodejs.org (checksum-verified), once per major. --}}
node_major=@sh((string) (int) $nodeMajor)
node_dir="$HOME/.upentra/node/v$node_major"
if [ ! -x "$node_dir/bin/node" ]; then
    case "$(uname -m)" in
        x86_64) node_arch=x64 ;;
        aarch64 | arm64) node_arch=arm64 ;;
        *) echo "Node $node_major isn't available for $(uname -m)." >&2; exit 1 ;;
    esac
    echo "Installing Node $node_major..."
    node_url="https://nodejs.org/dist/latest-v$node_major.x"
    node_tmp=$(mktemp -d)
    curl -fsSL --retry 3 "$node_url/SHASUMS256.txt" -o "$node_tmp/SHASUMS256.txt"
    node_file=$(grep -oE "node-v$node_major\.[0-9]+\.[0-9]+-linux-$node_arch\.tar\.gz" "$node_tmp/SHASUMS256.txt" | head -n 1 || true)
    if [ -z "$node_file" ]; then
        rm -rf "$node_tmp"
        echo "Couldn't find Node $node_major for this server on nodejs.org." >&2
        exit 1
    fi
    curl -fsSL --retry 3 "$node_url/$node_file" -o "$node_tmp/$node_file"
    if ! (cd "$node_tmp" && grep "  $node_file\$" SHASUMS256.txt | sha256sum -c --status -); then
        rm -rf "$node_tmp"
        echo "The Node $node_major download didn't match its checksum." >&2
        exit 1
    fi
    mkdir -p "$node_tmp/node" "$HOME/.upentra/node"
    tar -xzf "$node_tmp/$node_file" -C "$node_tmp/node" --strip-components=1
    {{-- Another deploy may have installed it meanwhile; theirs is just as good. --}}
    mv -T "$node_tmp/node" "$node_dir" 2>/dev/null || true
    rm -rf "$node_tmp"
fi
export PATH="$node_dir/bin:$PATH"
echo "Using Node $(node -v)."
@endif

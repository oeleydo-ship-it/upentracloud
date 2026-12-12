{{-- Installs rustup and the stable toolchain for the current user ($HOME/.cargo), checked against the published sha256. --}}
case "$(uname -m)" in
    x86_64) rust_triple=x86_64-unknown-linux-gnu ;;
    aarch64 | arm64) rust_triple=aarch64-unknown-linux-gnu ;;
    *) echo "Rust isn't available for $(uname -m)." >&2; exit 1 ;;
esac
echo 'Installing Rust...'
rust_tmp=$(mktemp -d)
rust_url="https://static.rust-lang.org/rustup/dist/$rust_triple/rustup-init"
curl -fsSL --retry 3 --proto '=https' "$rust_url" -o "$rust_tmp/rustup-init"
curl -fsSL --retry 3 --proto '=https' "$rust_url.sha256" -o "$rust_tmp/rustup-init.sha256"
if [ "$(cut -d ' ' -f 1 "$rust_tmp/rustup-init.sha256")" != "$(sha256sum "$rust_tmp/rustup-init" | cut -d ' ' -f 1)" ]; then
    rm -rf "$rust_tmp"
    echo "The rustup download didn't match its checksum." >&2
    exit 1
fi
chmod +x "$rust_tmp/rustup-init"
"$rust_tmp/rustup-init" -y -q --no-modify-path --profile minimal --default-toolchain stable
rm -rf "$rust_tmp"

@if ($toolchain === 'go')
{{-- Go from provisioning, else one installed for upentra on the first Go deploy (servers provisioned before Go support). --}}
if [ -x /usr/local/go/bin/go ]; then go_root=/usr/local/go; else go_root="$HOME/.upentra/go"; fi
if [ ! -x "$go_root/bin/go" ]; then
@include('scripts::toolchains.install-go')
fi
export PATH="$go_root/bin:$HOME/go/bin:$PATH"
{{-- Go 1.21+ fetches the release a go.mod's go or toolchain line asks for. --}}
export GOTOOLCHAIN=auto
echo "Using $(go version)."
@elseif ($toolchain === 'rust')
export CARGO_HOME="$HOME/.cargo" RUSTUP_HOME="$HOME/.rustup"
if [ ! -x "$CARGO_HOME/bin/cargo" ]; then
@include('scripts::toolchains.install-rust')
fi
export PATH="$CARGO_HOME/bin:$PATH"
{{-- rustc links with the system C compiler; crates such as openssl-sys need pkg-config and the OpenSSL headers. --}}
if ! command -v cc >/dev/null 2>&1; then
    echo 'Installing the C build tools Rust links with (build-essential, pkg-config, libssl-dev)...'
    sudo DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=300 install -y -q build-essential pkg-config libssl-dev >/dev/null
fi
@endif

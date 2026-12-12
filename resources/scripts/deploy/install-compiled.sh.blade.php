set -euo pipefail
cd @sh($release)
{{-- For libraries such as dotenvy and godotenv; the process gets every variable from .env.json when it starts. --}}
ln -sfn @sh($appPath.'/shared/.env.node') .env
@include('scripts::deploy.use-toolchain')
@if ($toolchain === 'rust')
if [ -f rust-toolchain.toml ] || [ -f rust-toolchain ]; then
    echo 'Installing the toolchain rust-toolchain asks for...'
    rustup toolchain install
fi
echo "Using $(cargo --version)."
if [ -f Cargo.lock ]; then cargo fetch --locked; else cargo fetch; fi
@else
go mod download
@endif

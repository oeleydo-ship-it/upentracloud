set -euo pipefail
cd @sh($release)
@include('scripts::deploy.use-toolchain')
@if ($toolchain === 'rust')
{{-- One target folder for every release, so a deploy only recompiles what changed. --}}
export CARGO_TARGET_DIR=@sh($appPath.'/shared/cargo-target')
@endif
rm -rf .upentra
mkdir -p .upentra/bin
@if (($buildCommand ?? null) !== null)
echo "Running the build command from the app's settings."
bash -eo pipefail -c @sh($buildCommand)
@elseif ($toolchain === 'rust')
if [ -f Cargo.lock ]; then locked=(--locked); else locked=(); fi
cargo build --release "${locked[@]}"
{{-- The binary Cargo.toml names: default-run, else the only bin target, else the one named after the package. The shared
     target folder changes on the next build, so the release keeps its own copy. --}}
bin=$(cargo metadata --no-deps --format-version 1 | jq -r --arg manifest "$PWD/Cargo.toml" '
    (.packages[] | select(.manifest_path == $manifest)) as $p
    | [$p.targets[] | select(.kind | index("bin")) | .name] as $bins
    | if $p.default_run then $p.default_run
      elif ($bins | length) == 1 then $bins[0]
      elif ($bins | index($p.name)) then $p.name
      else empty end' 2>/dev/null || true)
if [ -n "$bin" ] && [ -x "$CARGO_TARGET_DIR/release/$bin" ]; then
    cp "$CARGO_TARGET_DIR/release/$bin" ".upentra/bin/$bin"
fi
@else
GOBIN="$PWD/.upentra/bin" go install -trimpath ./...
@endif
@if (($startCommand ?? null) === null)
{{-- The program to start: the one binary the build left in .upentra/bin, unless the build linked .upentra/app itself. --}}
if [ ! -e .upentra/app ]; then
    mapfile -t binaries < <(find .upentra/bin -maxdepth 1 -type f -perm -u+x -printf '%f\n' | sort)
    if [ "${#binaries[@]}" -eq 1 ]; then
        ln -sfn "bin/${binaries[0]}" .upentra/app
        echo "Built ${binaries[0]}."
    elif [ "${#binaries[@]}" -eq 0 ]; then
        echo "The build left no program in .upentra/bin. Set a Start command in the app's Settings, or a Build command that puts the server's binary in .upentra/bin." >&2
        exit 1
    else
        echo "The build made several programs (${binaries[*]}). Set a Start command in the app's Settings, such as ./.upentra/bin/${binaries[0]}." >&2
        exit 1
    fi
fi
@endif

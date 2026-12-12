set -euo pipefail
{{-- On the build machine, as root: clone the commit the server cloned, then drop the deploy key. --}}
export GIT_SSH_COMMAND="ssh -i /root/build/.deploy_key -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"
export GIT_TERMINAL_PROMPT=0
@include('scripts::deploy.git-credentials')
release=/root/build/app
rm -rf "$release"
git clone --depth 50 --branch @sh($branch) -- @sh($repositoryUrl) "$release"
@if (($commitSha ?? null) !== null)
if ! git -C "$release" checkout --quiet @sh($commitSha) 2>/dev/null; then
    git -C "$release" fetch --quiet --depth 50 origin @sh($commitSha)
    git -C "$release" checkout --quiet @sh($commitSha)
fi
@endif
rm -f /root/build/.deploy_key
@if (($pin ?? null) !== null)
@if (str_starts_with($pin, 'bun@'))
{{-- The server's bun version, installed for root and put on every script's PATH. --}}
curl -fsSL https://bun.sh/install | bash -s @sh('bun-v'.substr($pin, 4))
ln -sfn /root/.bun/bin/bun /usr/local/bin/bun
@else
{{-- package.json names no packageManager: use the server's version of it. --}}
corepack prepare @sh($pin) --activate
@endif
@endif
echo "Build machine: cloned $(git -C "$release" rev-parse --short HEAD)."

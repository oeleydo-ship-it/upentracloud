set -euo pipefail
export GIT_SSH_COMMAND="ssh -i @sh($keyFile) -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new"
export GIT_TERMINAL_PROMPT=0
@include('scripts::deploy.git-credentials')
release=@sh($release)
rm -rf "$release"
git clone --depth 50 --branch @sh($branch) -- @sh($repositoryUrl) "$release"
@if ($commitSha !== null)
if ! git -C "$release" checkout --quiet @sh($commitSha) 2>/dev/null; then
    git -C "$release" fetch --quiet --depth 50 origin @sh($commitSha)
    git -C "$release" checkout --quiet @sh($commitSha)
fi
@endif
echo "::sha:: $(git -C "$release" rev-parse HEAD)"
echo "::message:: $(git -C "$release" log -1 --format=%s)"

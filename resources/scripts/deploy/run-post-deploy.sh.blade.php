@if (($postDeploy ?? null) !== null)
{{-- The app's own post-deploy commands (Settings), run in the new release before traffic moves to it.
     Any failure exits with $postDeployExit so the deploy can say which step failed. --}}
echo "Running the post-deploy commands from the app's settings."
post_deploy_status=0
bash -eo pipefail -c @sh($postDeploy) || post_deploy_status=$?
if [ "$post_deploy_status" -ne 0 ]; then
    echo "The post-deploy commands exited with status $post_deploy_status." >&2
    exit {{ (int) ($postDeployExit ?? 1) }}
fi
@endif

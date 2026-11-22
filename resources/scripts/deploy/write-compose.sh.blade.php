set -euo pipefail
# Writes the installed template's compose file into the release. Values aren't in it:
# compose reads them from .env, the 0600 shared file uploaded over SFTP.
release=@sh($release)
mkdir -p "$release"
printf '%s' @sh(base64_encode($compose)) | base64 -d > "$release/compose.yaml"
ln -sfn @sh($appPath.'/shared/.env') "$release/.env"
echo 'Wrote compose.yaml.'

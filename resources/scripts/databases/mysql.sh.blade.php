set -euo pipefail
# The statements are base64-encoded so no value can end a quote or heredoc;
# they are piped to the client, never passed on its command line.
printf '%s' @sh($sql) | base64 -d | mysql --protocol=socket -u root --batch
echo "Done."

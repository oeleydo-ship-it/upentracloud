set -eu
# Served for an install link that is unknown, expired, already used or replaced, so the
# terminal shows why instead of curl's bare "The requested URL returned error: 404".
echo 'This Upentra connect command has expired or was already used.' >&2
echo 'Open the server in Upentra and click "Show a new install command", then run the new command within 60 minutes. Each command works once.' >&2
echo 'If the server already shows "Connecting" or "Provisioning", it is connected: nothing else to run.' >&2
exit 1

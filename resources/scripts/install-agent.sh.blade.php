set -euo pipefail
# Installs the Upentra metrics agent: a script run every 30 s by a systemd timer.
# The token lives only in /etc/upentra/agent.env (root, 0600) and is never printed.

umask 077
install -d -m 700 /etc/upentra
printf 'UPENTRA_URL=%s\n' @sh($ingestUrl) > /etc/upentra/agent.env
chmod 600 /etc/upentra/agent.env
# curl reads the header from this file, so the token never appears in a process list.
printf 'Authorization: Bearer %s\n' @sh($agentToken) > /etc/upentra/agent-auth.header
chmod 600 /etc/upentra/agent-auth.header

cat > /usr/local/bin/upentra-agent <<'AGENT'
#!/usr/bin/env bash
@include('scripts::upentra-agent')
AGENT
chmod 755 /usr/local/bin/upentra-agent

cat > /etc/systemd/system/upentra-agent.service <<'UNIT'
[Unit]
Description=Upentra metrics agent
After=network-online.target

[Service]
Type=oneshot
EnvironmentFile=/etc/upentra/agent.env
ExecStart=/bin/bash /usr/local/bin/upentra-agent
UNIT

cat > /etc/systemd/system/upentra-agent.timer <<'UNIT'
[Unit]
Description=Send server metrics to Upentra every 30 seconds

[Timer]
OnBootSec=30s
OnUnitActiveSec=30s
AccuracySec=1s

[Install]
WantedBy=timers.target
UNIT

systemctl daemon-reload
systemctl enable --now upentra-agent.timer
echo 'Upentra agent installed.'

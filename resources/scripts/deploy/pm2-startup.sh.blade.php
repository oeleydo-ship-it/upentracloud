{{-- pm2 brings its saved apps back after a reboot only through a systemd unit; servers provisioned before it have none. Uses the system Node. --}}
if command -v systemctl >/dev/null 2>&1 && ! systemctl is-enabled --quiet pm2-upentra 2>/dev/null; then
    sudo env PATH="$PATH" "$(command -v pm2 || echo pm2)" startup systemd -u upentra --hp /home/upentra >/dev/null 2>&1 \
        || echo 'Note: pm2 could not be set to start the apps at boot.' >&2
fi

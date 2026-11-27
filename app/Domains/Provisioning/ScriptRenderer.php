<?php

declare(strict_types=1);

namespace App\Domains\Provisioning;

use Illuminate\Contracts\View\Factory;

/**
 * Renders bash scripts from resources/scripts/*.sh.blade.php (view namespace `scripts`,
 * registered by ProvisioningServiceProvider).
 *
 * Every user-influenced value must be written with @sh($value), which emits it
 * through escapeshellarg(). Never use {{ }} (HTML-escapes) or {!! !!} for input.
 */
final class ScriptRenderer
{
    private const SHEBANG = "#!/usr/bin/env bash\n";

    public function __construct(private readonly Factory $views) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function render(string $script, array $data = []): string
    {
        // PHP drops a leading "#!" line from any file it runs (compiled views included),
        // so templates start at `set -euo pipefail` and the shebang is added here.
        /** @var view-string $view */
        $view = "scripts::{$script}";

        $rendered = str_replace(["\r\n", "\r"], "\n", $this->views->make($view, $data)->render());

        return self::SHEBANG.$rendered;
    }

    /**
     * Renders a script that, run as root, runs $script as another user. The body travels
     * base64-encoded (no heredoc delimiter a value could close) into a temp file, and
     * stdin is /dev/null so nothing in the script can swallow it.
     *
     * @param  array<string, mixed>  $data
     */
    public function renderAsUser(string $script, array $data = [], string $user = 'upentra'): string
    {
        if (preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user) !== 1) {
            throw new \InvalidArgumentException('Invalid system user name.');
        }

        $body = base64_encode($this->render($script, $data));

        return self::SHEBANG."set -euo pipefail\n"
            ."script=\$(mktemp)\n"
            ."trap 'rm -f \"\$script\"' EXIT\n"
            ."printf '%s' '{$body}' | base64 -d > \"\$script\"\n"
            ."chmod 644 \"\$script\"\n"
            ."cd /home/{$user}\n"
            ."sudo -u {$user} -H bash \"\$script\" </dev/null\n";
    }

    /**
     * cloud-init user data that authorises the server key for root on first boot.
     * Values are JSON-encoded, which is valid YAML and escapes everything.
     */
    public function cloudInit(string $publicKey): string
    {
        return "#cloud-config\n"
            ."disable_root: false\n"
            ."ssh_pwauth: false\n"
            ."chpasswd:\n"
            ."  expire: false\n"
            ."ssh_authorized_keys:\n"
            .'  - '.json_encode($publicKey, JSON_UNESCAPED_SLASHES)."\n"
            ."runcmd:\n"
            ."  - [passwd, -l, root]\n"
            ."  - [chage, -d, -1, -E, -1, -M, -1, root]\n";
    }
}

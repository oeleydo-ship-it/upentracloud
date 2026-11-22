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

        return self::SHEBANG.$this->views->make($view, $data)->render();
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
            ."ssh_authorized_keys:\n"
            .'  - '.json_encode($publicKey, JSON_UNESCAPED_SLASHES)."\n";
    }
}

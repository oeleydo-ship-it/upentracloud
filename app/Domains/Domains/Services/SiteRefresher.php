<?php

declare(strict_types=1);

namespace App\Domains\Domains\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use RuntimeException;

/**
 * Re-installs an app's nginx site after its domains or certificates change. Apps that
 * have never deployed are skipped: their first deploy installs the site.
 */
final class SiteRefresher
{
    public function __construct(
        private readonly SiteConfig $site,
        private readonly ScriptRenderer $scripts,
        private readonly SshService $ssh,
    ) {}

    /**
     * @throws SshException
     * @throws RuntimeException when nginx rejects the configuration
     */
    public function refresh(Application $app): void
    {
        $type = $app->detected_type ?? $app->type;

        if ($type === AppType::Auto || ! $app->deployments()->where('status', DeploymentStatus::Completed)->exists()) {
            return;
        }

        $activePort = $app->active_color === 'green' ? $app->port_green : $app->port_blue;
        $result = $this->ssh->runScript($app->server, $this->scripts->render('deploy.install-site', [
            'slug' => $app->slug,
            'config' => $this->site->render($app, $type),
            'upstreamPort' => $type->isProxied() ? $activePort : null,
        ]), timeout: 120);

        if (! $result->successful()) {
            throw new RuntimeException("nginx rejected the site configuration for {$app->slug}: ".trim(substr($result->output, -500)));
        }
    }
}

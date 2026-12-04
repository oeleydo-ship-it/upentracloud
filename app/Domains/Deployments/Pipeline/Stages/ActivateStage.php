<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use App\Domains\Deployments\Services\SiteConfig;

/**
 * Proxied types (Next.js, Node, Docker) start the release on the idle color's port;
 * traffic moves only after the health check passes. PHP and static apps get their
 * nginx site refreshed and the `current` symlink swapped atomically.
 */
final class ActivateStage implements PipelineStage
{
    public function __construct(private readonly SiteConfig $site) {}

    public function name(): DeploymentStatus
    {
        return DeploymentStatus::Deploying;
    }

    public function appliesTo(AppType $type): bool
    {
        return true;
    }

    public function run(DeploymentContext $context): void
    {
        $app = $context->app;

        if ($app->isTemplate()) {
            $this->activateTemplate($context);

            return;
        }

        if ($context->type->isProxied()) {
            $context->color = $app->active_color === 'blue' ? 'green' : 'blue';
            $port = $context->color === 'blue' ? $app->port_blue : $app->port_green;

            if ($port === null) {
                throw new DeploymentFailed('This app has no ports. Delete it and create it again as a Node, Next.js or Docker app.');
            }

            self::ensureEnvWritable($context);

            $context->run($context->type === AppType::Docker ? 'deploy.activate-docker' : 'deploy.activate-node', [
                'appPath' => $app->path(),
                'release' => $context->releasePath,
                'slug' => $app->slug,
                'color' => $context->color,
                'port' => $port,
                'packageManager' => $context->packageManager,
                'nodeMajor' => $context->nodeMajor,
            ], failure: "The new release didn't start. See the Deploying output.", timeout: 1800);

            return;
        }

        $this->installSite($context);

        $data = [
            'appPath' => $app->path(),
            'release' => $context->releasePath,
            'reloadFpm' => true,
            'webDirectory' => $this->site->webDirectory($app, $context->type, $context->package),
        ];
        $result = $context->type === AppType::Laravel
            ? $context->run('deploy.activate-laravel', $data, failure: "Couldn't switch to the new release. See the Deploying output.")
            : $context->run('deploy.activate-static', $data, failure: "Couldn't switch to the new release. See the Deploying output.");

        $previous = DeploymentContext::marker($result->output, 'previous');
        $context->previousRelease = $previous !== null && $previous !== '' && $previous !== $context->releasePath ? $previous : null;

        if ($context->type === AppType::Laravel) {
            app(LaravelAppSetup::class)->syncEnabledServices($app, $context->deployment->triggeredBy);
        }
    }

    /**
     * Docker and Node read env files that can't hold every character, so a value that
     * would be dropped stops the deploy instead of starting the app without it.
     *
     * @throws DeploymentFailed
     */
    private static function ensureEnvWritable(DeploymentContext $context): void
    {
        $format = $context->type === AppType::Docker ? 'docker' : 'node';
        $keys = EnvRenderer::unwritable($context->app, $format);

        if ($keys === []) {
            return;
        }

        $what = $format === 'docker'
            ? "Docker env files can't hold line breaks"
            : "Node env files can't hold a value with ', ` and \" all in it";
        throw new DeploymentFailed(implode(', ', $keys).": {$what}. Change it in the Environment tab, then deploy again.");
    }

    /**
     * Marketplace apps hold data in named volumes, so they never run two copies:
     * the compose project is updated in place on the blue port and nginx points there.
     */
    private function activateTemplate(DeploymentContext $context): void
    {
        $app = $context->app;
        $port = $app->port_blue ?? throw new DeploymentFailed('This app has no port. Delete it and install it again.');
        $context->color = 'blue';

        $context->run('deploy.activate-template', [
            'release' => $context->releasePath,
            'project' => $app->composeProject(),
        ], failure: "The app's containers didn't start. See the Deploying output.", timeout: 1800);
        $context->run('deploy.install-site', $this->site->installData($app, AppType::Docker, null, $port),
            failure: 'nginx rejected the site configuration.', asRoot: true, timeout: 120);
        $context->run('deploy.switch-upstream', ['slug' => $app->slug, 'upstreamPort' => $port], failure: "nginx didn't accept the app's port.", timeout: 120);
    }

    private function installSite(DeploymentContext $context): void
    {
        $context->run('deploy.install-site', $this->site->installData($context->app, $context->type, $context->package, null),
            failure: 'nginx rejected the site configuration.', asRoot: true, timeout: 120);
    }
}

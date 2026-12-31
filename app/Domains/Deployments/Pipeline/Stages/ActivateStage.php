<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Servers\Services\PhpVersionManager;

/**
 * Proxied types (Next.js, Node, Rust, Go, Docker) start the release on the idle color's port;
 * traffic moves only after the health check passes. PHP and static apps get their
 * nginx site refreshed and the `current` symlink swapped atomically.
 */
final class ActivateStage implements PipelineStage
{
    /** Exit code of a deploy script whose custom post-deploy commands failed (see run-post-deploy). */
    public const POST_DEPLOY_EXIT = 86;

    public const POST_DEPLOY_FAILED = 'The custom post-deploy commands failed, so traffic stays on the previous release. '
        ."See the Deploying output, fix the commands in the app's Settings, then deploy again.";

    /** Exit codes of activate-docker: no Docker on the server, no Dockerfile at the configured path. */
    public const DOCKER_MISSING_EXIT = 87;

    public const DOCKERFILE_MISSING_EXIT = 88;

    public const DOCKER_MISSING = "Docker isn't installed on this server. Install it from the server's Docker tab, then deploy again.";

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

        $this->runPostDeploy($context);

        if ($context->type->isProxied()) {
            $context->color = $app->active_color === 'blue' ? 'green' : 'blue';
            $port = $context->color === 'blue' ? $app->port_blue : $app->port_green;

            if ($port === null) {
                throw new DeploymentFailed('This app has no ports. Delete it and create it again as a Node, Next.js, Docker, Go or Rust app.');
            }

            self::ensureEnvWritable($context);

            $inDocker = $app->runsInDocker($context->type);
            $script = match (true) {
                $inDocker => 'deploy.activate-docker',
                $context->type->isCompiled() => 'deploy.activate-binary',
                default => 'deploy.activate-node',
            };

            $context->run($script, [
                'appPath' => $app->path(),
                'release' => $context->releasePath,
                'slug' => $app->slug,
                'color' => $context->color,
                'port' => $port,
                'packageManager' => $context->packageManager,
                'nodeMajor' => $context->nodeMajor,
                'startCommand' => $app->start_command,
                // Rust and Go built with Docker: one Dockerfile, built with its own folder as the context.
                'dockerfile' => $inDocker && $context->type->isCompiled() ? $app->dockerfilePath() : null,
                'containerPort' => $app->containerPort(),
            ], failure: "The new release didn't start. See the Deploying output.", timeout: 1800, exitReasons: [
                self::DOCKER_MISSING_EXIT => self::DOCKER_MISSING,
                self::DOCKERFILE_MISSING_EXIT => "There's no {$app->dockerfilePath()} in the repository. Set the Dockerfile path in the app's Settings, then deploy again.",
            ]);

            return;
        }

        $this->installSite($context);

        $data = [
            'appPath' => $app->path(),
            'release' => $context->releasePath,
            'reloadFpm' => true,
            'phpBin' => PhpVersionManager::binaryFor($app->phpVersion()),
            'fpmService' => PhpVersionManager::fpmServiceFor($app->phpVersion()),
            'webDirectory' => $this->site->webDirectory($app, $context->type, $context->package),
            'postDeploy' => self::postDeploy($context),
            'postDeployExit' => self::POST_DEPLOY_EXIT,
        ];
        $result = $context->type === AppType::Laravel
            ? $context->run('deploy.activate-laravel', $data, failure: "Couldn't switch to the new release. See the Deploying output.",
                exitReasons: [self::POST_DEPLOY_EXIT => self::POST_DEPLOY_FAILED])
            : $context->run('deploy.activate-static', $data, failure: "Couldn't switch to the new release. See the Deploying output.");

        $previous = DeploymentContext::marker($result->output, 'previous');
        $context->previousRelease = $previous !== null && $previous !== '' && $previous !== $context->releasePath ? $previous : null;

        if ($context->type === AppType::Laravel) {
            app(LaravelAppSetup::class)->syncEnabledServices($app, $context->deployment->triggeredBy);
        }
    }

    /**
     * The app's custom post-deploy commands, run as upentra in the new release once it is built
     * and before traffic moves to it. A rollback re-activates a release that already ran them.
     */
    private static function postDeploy(DeploymentContext $context): ?string
    {
        return $context->isRollback() ? null : $context->app->deploy_script;
    }

    /**
     * Node types and Rust or Go built on the server run the post-deploy commands on their own,
     * before the release starts (or, for a static React build, before nginx serves it). Laravel runs them inside activate-laravel,
     * after migrations and before the `current` symlink moves.
     *
     * @throws DeploymentFailed
     */
    private function runPostDeploy(DeploymentContext $context): void
    {
        $commands = self::postDeploy($context);

        $native = $context->type->isCompiled() && ! $context->app->runsInDocker($context->type);
        if ($commands === null || ! ($context->type->usesNode() || $native)) {
            return;
        }

        $context->run('deploy.post-deploy', [
            'release' => $context->releasePath,
            'nodeMajor' => $context->nodeMajor,
            'toolchain' => $native ? $context->type->toolchain() : null,
            'postDeploy' => $commands,
            'postDeployExit' => self::POST_DEPLOY_EXIT,
        ], failure: self::POST_DEPLOY_FAILED);
    }

    /**
     * Docker and Node read env files that can't hold every character, so a value that
     * would be dropped stops the deploy instead of starting the app without it.
     *
     * @throws DeploymentFailed
     */
    private static function ensureEnvWritable(DeploymentContext $context): void
    {
        if ($context->type->isCompiled() && ! $context->app->runsInDocker($context->type)) {
            return; // Rust and Go binaries get every value from .env.json.
        }

        $format = $context->app->runsInDocker($context->type) ? 'docker' : 'node';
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

        // Compose waits for one-shot database migrations before starting dependent services.
        // Reserve the readiness window and ten minutes for other deployment steps.
        $readySeconds = $app->templateInstall?->template?->ready_timeout ?? 300;
        $startupSeconds = min(2400, RunDeployment::TIMEOUT_SECONDS - 600 - $readySeconds);
        $context->run('deploy.activate-template', [
            'release' => $context->releasePath,
            'project' => $app->composeProject(),
        ], failure: "The app's containers didn't start. See the Deploying output.", timeout: $startupSeconds);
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

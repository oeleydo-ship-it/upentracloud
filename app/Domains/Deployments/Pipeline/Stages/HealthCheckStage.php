<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Exceptions\SshException;
use Throwable;

/**
 * Checks the new release answers (after up to 60 s for it to start, 3 tries, 2xx/3xx). Proxied: on the idle color's port,
 * then nginx is pointed at it and the old color stopped. PHP/static: through nginx with
 * the internal hostname; a failure re-points `current` at the previous release.
 * A failed check never leaves traffic on the broken release.
 */
final class HealthCheckStage implements PipelineStage
{
    public function __construct(private readonly SiteConfig $site) {}

    public function name(): DeploymentStatus
    {
        return DeploymentStatus::Testing;
    }

    public function appliesTo(AppType $type): bool
    {
        return true;
    }

    public function run(DeploymentContext $context): void
    {
        $app = $context->app;
        $path = str_starts_with($app->health_check_path, '/') ? $app->health_check_path : '/'.$app->health_check_path;

        if ($app->isTemplate()) {
            $this->waitForTemplate($context, $path);

            return;
        }

        if ($context->type->isProxied()) {
            $port = $context->color === 'blue' ? $app->port_blue : $app->port_green;
            $pm2Name = $app->runsInDocker($context->type) ? null : "{$app->slug}-{$context->color}";
            $code = $this->check($context, "http://127.0.0.1:{$port}{$path}", null, $pm2Name);

            if ($code !== null) {
                $this->stopColor($context, (string) $context->color);

                throw new DeploymentFailed($this->failure($code, $app->active_color !== null));
            }

            $context->run('deploy.install-site', $this->site->installData($app, $context->type, $context->package, $port),
                failure: 'nginx rejected the site configuration.', asRoot: true, timeout: 120);
            $context->run('deploy.switch-upstream', ['slug' => $app->slug, 'upstreamPort' => $port], failure: "nginx didn't accept the switch to the new release.", timeout: 120);

            // Traffic is on the new color now: record it before anything else can fail, so a
            // deploy that dies here never treats the live color as idle next time.
            $previousColor = $app->active_color;
            $app->forceFill(['active_color' => $context->color])->save();

            if ($previousColor !== null && $previousColor !== $context->color) {
                $this->stopColor($context, $previousColor);
            }

            return;
        }

        try {
            $code = $this->check($context, "http://127.0.0.1{$path}", SiteConfig::internalHostname($app));
        } catch (SshException $e) {
            // `current` already points at the unchecked release: try to switch back anyway.
            try {
                $this->rollBack($context);
            } catch (Throwable $rollback) {
                report($rollback);
            }

            throw $e;
        }

        if ($code === null) {
            return;
        }

        $this->rollBack($context);

        throw new DeploymentFailed($this->failure($code, $context->previousRelease !== null));
    }

    /** PHP and static apps: point `current` back at the previous release, if there is one. */
    private function rollBack(DeploymentContext $context): void
    {
        if ($context->previousRelease === null) {
            return;
        }

        $context->run('deploy.rollback', [
            'appPath' => $context->app->path(),
            'release' => $context->previousRelease,
            'reloadFpm' => $context->type === AppType::Laravel,
            'fpmService' => PhpVersionManager::fpmServiceFor($context->app->phpVersion()),
        ], failure: "The new release didn't pass its health check and switching back failed. Roll back from the deployments list.", timeout: 120);
    }

    /** @return string|null the failing HTTP code ('000' for no response), or null when healthy */
    private function check(DeploymentContext $context, string $url, ?string $host, ?string $pm2Name = null): ?string
    {
        // Up to 60 s waiting for the app to answer, then three tries; a pm2 app's logs are shown on failure.
        $result = $context->attempt('deploy.health-check', ['url' => $url, 'hostHeader' => $host, 'pm2Name' => $pm2Name], timeout: 200);

        if ($result->successful() && ! $result->timedOut) {
            return null;
        }

        preg_match_all('/^::http::[ 	]*(\d{3})/m', $result->output, $matches);
        $codes = $matches[1];

        return $codes === [] ? '000' : $codes[array_key_last($codes)];
    }

    /** Marketplace apps can take minutes on first start (migrations, site setup); wait for them. */
    private function waitForTemplate(DeploymentContext $context, string $path): void
    {
        $app = $context->app;
        $template = $app->templateInstall?->template;
        $timeout = $template->ready_timeout ?? 300;

        $result = $context->attempt('deploy.wait-ready', [
            'url' => "http://127.0.0.1:{$app->port_blue}{$path}",
            'timeout' => $timeout,
            'release' => $context->releasePath,
            'project' => $app->composeProject(),
        ], timeout: $timeout + 120);

        if (! $result->successful() || $result->timedOut) {
            throw new DeploymentFailed(($template->name ?? $app->name)." didn't start within {$timeout} seconds. See the Testing output.");
        }
    }

    private function stopColor(DeploymentContext $context, string $color): void
    {
        $mode = $context->app->runsInDocker($context->type) ? 'docker' : 'node';

        try {
            $context->run('deploy.stop-color', ['slug' => $context->app->slug, 'color' => $color, 'stopMode' => $mode], failure: 'stop failed', timeout: 120);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function failure(string $code, bool $previousServing): string
    {
        $what = $code === '000' ? 'no response' : "HTTP {$code}";

        return "The new release didn't pass its health check ({$what}).".($previousServing ? ' The previous release is still serving.' : '');
    }
}

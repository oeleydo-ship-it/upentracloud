<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\BuildBoost\Services\BoostedBuild;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;
use App\Domains\Servers\Services\PhpVersionManager;

/** Composer for Laravel; the lockfile's package manager for Node types; the toolchain and dependencies for Rust and Go. */
final class InstallStage implements PipelineStage
{
    public function name(): DeploymentStatus
    {
        return DeploymentStatus::Installing;
    }

    public function appliesTo(AppType $type): bool
    {
        return $type === AppType::Laravel || $type->usesNode() || $type->isCompiled();
    }

    public function run(DeploymentContext $context): void
    {
        $boosted = app(BoostedBuild::class);
        if ($boosted->applies($context)) {
            $boosted->install($context);

            return;
        }

        $data = ['appPath' => $context->app->path(), 'release' => $context->releasePath, 'packageManager' => $context->packageManager, 'nodeMajor' => $context->nodeMajor];

        if ($context->type->isCompiled()) {
            if ($context->app->runsInDocker($context->type)) {
                $context->output("Built from the Dockerfile while deploying.\n");

                return;
            }

            $what = $context->type === AppType::Rust ? 'cargo fetch' : 'go mod download';
            $context->run('deploy.install-compiled', [...$data, 'toolchain' => $context->type->toolchain()], failure: "{$what} failed. See the Installing output.");

            return;
        }

        if ($context->type === AppType::Laravel) {
            $setup = app(LaravelAppSetup::class);
            $data['laravelPackages'] = $setup->packagesForDeploy($context->app);
            // Horizon's and Pulse's gates deny everyone in production; see AppDashboards.
            $data['dashboardInstall'] = $setup->dashboardInstallScript($context->app);
            $data['phpBin'] = PhpVersionManager::binaryFor($context->app->phpVersion());
            $context->run('deploy.install-laravel', $data, failure: 'composer install failed. See the Installing output.');

            return;
        }

        $context->run('deploy.install-node', $data, failure: "{$context->packageManager} install failed. See the Installing output.");
    }
}

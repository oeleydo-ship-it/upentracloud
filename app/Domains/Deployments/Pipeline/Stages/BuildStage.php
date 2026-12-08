<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\BuildBoost\Services\BoostedBuild;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;

/** Runs the package.json build script. Laravel apps with a package.json get their front end built too. */
final class BuildStage implements PipelineStage
{
    public function name(): DeploymentStatus
    {
        return DeploymentStatus::Building;
    }

    public function appliesTo(AppType $type): bool
    {
        return $type === AppType::Laravel || $type->usesNode();
    }

    /** What to try when a build is killed for memory; most often a monorepo building many packages at once. */
    public const OUT_OF_MEMORY_HELP = 'To build with less memory, set a Build command in the app\'s Settings that builds one package at a time, '
        .'such as `turbo run build --concurrency=1` (add `--filter=<your app>...` to skip packages the app doesn\'t use), '
        .'or resize the server to one with more RAM, then deploy again. '
        .'Or turn on Build boost in the app\'s Settings to build on a temporary larger machine.';

    public function run(DeploymentContext $context): void
    {
        $boosted = app(BoostedBuild::class);
        if ($boosted->applies($context)) {
            $boosted->build($context);

            return;
        }

        $data = [
            'appPath' => $context->app->path(),
            'release' => $context->releasePath,
            'packageManager' => $context->packageManager,
            'nodeMajor' => $context->nodeMajor,
            'buildCommand' => $context->app->build_command,
        ];

        if ($context->type === AppType::Laravel) {
            if ($context->package === null && $context->app->build_command === null) {
                $context->output("No package.json, nothing to build.\n");

                return;
            }

            if ($context->package !== null) {
                $context->run('deploy.install-node', $data, failure: "{$context->packageManager} install failed. See the Building output.");
            }
        }

        $context->run('deploy.build-node', $data, failure: 'The build failed. See the Building output.', outOfMemoryHelp: self::OUT_OF_MEMORY_HELP);
    }
}

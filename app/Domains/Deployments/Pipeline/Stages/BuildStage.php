<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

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

    public function run(DeploymentContext $context): void
    {
        $data = ['appPath' => $context->app->path(), 'release' => $context->releasePath, 'packageManager' => $context->packageManager];

        if ($context->type === AppType::Laravel) {
            if ($context->package === null) {
                $context->output("No package.json, nothing to build.\n");

                return;
            }

            $context->run('deploy.install-node', $data, failure: "{$context->packageManager} install failed. See the Building output.");
        }

        $context->run('deploy.build-node', $data, failure: 'The build failed. See the Building output.');
    }
}

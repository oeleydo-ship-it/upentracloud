<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;

/** Checks the new release answers before the deploy counts as done. Completed in Task 10. */
final class HealthCheckStage implements PipelineStage
{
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
        throw new DeploymentFailed('Health checks are not available yet.');
    }
}

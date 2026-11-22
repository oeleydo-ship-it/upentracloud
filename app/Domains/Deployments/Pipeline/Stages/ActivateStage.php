<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline\Stages;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Pipeline\PipelineStage;

/** Puts the new release in front of traffic. Zero-downtime activation is completed in Task 10. */
final class ActivateStage implements PipelineStage
{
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
        throw new DeploymentFailed('Activation is not available yet.');
    }
}

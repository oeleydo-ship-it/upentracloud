<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Ssh\Exceptions\SshException;

/** One station of the deployment track. Stages run in DeploymentStatus::stages() order. */
interface PipelineStage
{
    public function name(): DeploymentStatus;

    /** Stages that don't apply to the (detected) app type are recorded as skipped. */
    public function appliesTo(AppType $type): bool;

    /**
     * @throws DeploymentFailed
     * @throws SshException
     */
    public function run(DeploymentContext $context): void;
}

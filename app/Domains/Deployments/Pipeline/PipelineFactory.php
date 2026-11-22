<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Pipeline\Stages\ActivateStage;
use App\Domains\Deployments\Pipeline\Stages\BuildStage;
use App\Domains\Deployments\Pipeline\Stages\CloneStage;
use App\Domains\Deployments\Pipeline\Stages\HealthCheckStage;
use App\Domains\Deployments\Pipeline\Stages\InstallStage;
use Illuminate\Contracts\Container\Container;

/** The five stations every deployment passes, whatever the app type (spec §10.3). */
final class PipelineFactory
{
    public function __construct(private readonly Container $container) {}

    /** @return list<PipelineStage> */
    public function stages(): array
    {
        return array_map(fn (string $class) => $this->container->make($class), [
            CloneStage::class,
            InstallStage::class,
            BuildStage::class,
            ActivateStage::class,
            HealthCheckStage::class,
        ]);
    }

    /** @return array<string, bool> stage => runs for this type */
    public function runsFor(AppType $type): array
    {
        $runs = [];

        foreach ($this->stages() as $stage) {
            $runs[$stage->name()->value] = $stage->appliesTo($type);
        }

        return $runs;
    }
}

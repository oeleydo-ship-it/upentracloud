<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    protected $model = Deployment::class;

    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'team_id' => fn (array $a) => Application::withoutTeamScope()->whereKey($a['application_id'])->value('team_id'),
            'status' => DeploymentStatus::Queued,
            'trigger' => 'manual',
            'branch' => 'main',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Worker>
 */
class WorkerFactory extends Factory
{
    protected $model = Worker::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory()->ready(),
            'team_id' => fn (array $attributes) => Server::withoutTeamScope()->whereKey($attributes['server_id'])->value('team_id'),
            'command' => 'php artisan queue:work',
            'directory' => '/home/upentra',
        ];
    }
}

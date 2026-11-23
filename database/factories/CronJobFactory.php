<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CronJob>
 */
class CronJobFactory extends Factory
{
    protected $model = CronJob::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory()->ready(),
            'team_id' => fn (array $attributes) => Server::withoutTeamScope()->whereKey($attributes['server_id'])->value('team_id'),
            'command' => 'php /home/upentra/backup.php',
            'expression' => '0 3 * * *',
        ];
    }
}

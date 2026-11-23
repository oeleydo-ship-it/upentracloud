<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatabaseInstance>
 */
class DatabaseInstanceFactory extends Factory
{
    protected $model = DatabaseInstance::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory()->ready(),
            'team_id' => fn (array $attributes) => Server::withoutTeamScope()->whereKey($attributes['server_id'])->value('team_id'),
            'engine' => DatabaseEngine::MySql,
            'name' => 'db_'.fake()->unique()->numberBetween(1, 99999),
        ];
    }
}

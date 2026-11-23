<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DatabaseUser>
 */
class DatabaseUserFactory extends Factory
{
    protected $model = DatabaseUser::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory()->ready(),
            'team_id' => fn (array $attributes) => Server::withoutTeamScope()->whereKey($attributes['server_id'])->value('team_id'),
            'engine' => DatabaseEngine::MySql,
            'username' => 'user_'.fake()->unique()->numberBetween(1, 99999),
            'password' => Str::random(32),
        ];
    }
}

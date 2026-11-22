<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Team>
 */
class TeamFactory extends Factory
{
    protected $model = Team::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'owner_id' => User::factory(),
            'personal_team' => false,
        ];
    }

    /** Attach the owner as an `owner` member after creation. */
    public function configure(): static
    {
        return $this->afterCreating(function (Team $team): void {
            $team->members()->syncWithoutDetaching([$team->owner_id => ['role' => TeamRole::Owner->value]]);
        });
    }
}

<?php

namespace Database\Seeders;

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local development data only. Every account's password is "password" (UserFactory default).
 *   admin@upentra.test – super admin, owner of "Acme Studio"
 *   dev@upentra.test   – developer on "Acme Studio"
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(TemplateSeeder::class);
        $this->call(PlanSeeder::class);

        if (app()->isProduction()) {
            $this->command?->warn('Refusing to seed demo accounts in production.');

            return;
        }

        $admin = User::factory()->withPersonalTeam()->superAdmin()->create([
            'name' => 'Ada Admin',
            'email' => 'admin@upentra.test',
        ]);

        $dev = User::factory()->withPersonalTeam()->create([
            'name' => 'Dev Example',
            'email' => 'dev@upentra.test',
        ]);

        $team = Team::factory()->for($admin, 'owner')->create(['name' => 'Acme Studio']);
        $team->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    }
}

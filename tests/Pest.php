<?php

declare(strict_types=1);

use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit', 'Arch', 'Integration');

/** A new user with $role on the server's team, switched to that team. */
function serverMember(Server $server, TeamRole $role): User
{
    $user = User::factory()->create();
    Team::query()->whereKey($server->team_id)->sole()->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user;
}

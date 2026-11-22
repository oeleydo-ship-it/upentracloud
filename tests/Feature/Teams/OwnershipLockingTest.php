<?php

declare(strict_types=1);

use App\Domains\Teams\Actions\ChangeMemberRole;
use App\Domains\Teams\Actions\RemoveMember;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Two owners demoting/removing each other concurrently must not leave a team ownerless.
 * Under REPEATABLE READ both would count 2 owners; each action must lock the team row
 * before counting so the second waits for the first.
 */
function lockedTeamQueries(callable $action): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    $action();

    return array_values(array_filter(
        $queries,
        fn (string $sql) => str_contains($sql, 'from `teams`') && str_contains($sql, 'for update'),
    ));
}

function twoOwnerTeam(): array
{
    $a = User::factory()->withPersonalTeam()->create();
    $team = Team::factory()->for($a, 'owner')->create();
    $b = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($b->id, ['role' => TeamRole::Owner->value]);

    return [$team, $a, $b];
}

it('locks the team row before counting owners when changing a role', function () {
    [$team, , $b] = twoOwnerTeam();

    expect(lockedTeamQueries(fn () => app(ChangeMemberRole::class)->handle($team, $b, TeamRole::Admin)))
        ->not->toBeEmpty();
});

it('locks the team row before counting owners when removing a member', function () {
    [$team, , $b] = twoOwnerTeam();

    expect(lockedTeamQueries(fn () => app(RemoveMember::class)->handle($team, $b)))
        ->not->toBeEmpty();
});

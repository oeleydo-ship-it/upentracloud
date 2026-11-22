<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;

const LAST_OWNER_MESSAGE = 'A team needs at least one owner. Make someone else an owner first.';

/** @return array{0: Team, 1: User} */
function teamOwnedBySomeone(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $team = Team::factory()->for($owner, 'owner')->create();

    return [$team, $owner];
}

function addMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($user->id, ['role' => $role->value]);

    return $user;
}

it('lets an admin change a developer to viewer', function () {
    [$team] = teamOwnedBySomeone();
    $admin = addMember($team, TeamRole::Admin);
    $dev = addMember($team, TeamRole::Developer);

    $this->actingAs($admin)->put("/teams/{$team->ulid}/members/{$dev->ulid}", ['role' => 'viewer'])->assertRedirect();

    expect($dev->roleOn($team))->toBe(TeamRole::Viewer);
});

it('does not let an admin change or remove an owner, or make owners', function () {
    [$team, $owner] = teamOwnedBySomeone();
    $admin = addMember($team, TeamRole::Admin);
    $dev = addMember($team, TeamRole::Developer);

    $this->actingAs($admin)->put("/teams/{$team->ulid}/members/{$owner->ulid}", ['role' => 'viewer'])->assertForbidden();
    $this->actingAs($admin)->delete("/teams/{$team->ulid}/members/{$owner->ulid}")->assertForbidden();
    $this->actingAs($admin)->put("/teams/{$team->ulid}/members/{$dev->ulid}", ['role' => 'owner'])->assertForbidden();

    expect($owner->roleOn($team))->toBe(TeamRole::Owner)
        ->and($dev->roleOn($team))->toBe(TeamRole::Developer);
});

it('lets an owner promote another member to owner', function () {
    [$team, $owner] = teamOwnedBySomeone();
    $admin = addMember($team, TeamRole::Admin);

    $this->actingAs($owner)->put("/teams/{$team->ulid}/members/{$admin->ulid}", ['role' => 'owner'])->assertRedirect();

    expect($admin->roleOn($team))->toBe(TeamRole::Owner);
});

it('keeps at least one owner', function () {
    [$team, $owner] = teamOwnedBySomeone();
    addMember($team, TeamRole::Admin);

    $this->actingAs($owner)->delete("/teams/{$team->ulid}/members/{$owner->ulid}")
        ->assertSessionHasErrors(['member' => LAST_OWNER_MESSAGE]);
    $this->actingAs($owner)->put("/teams/{$team->ulid}/members/{$owner->ulid}", ['role' => 'admin'])
        ->assertSessionHasErrors(['member' => LAST_OWNER_MESSAGE]);

    expect($owner->roleOn($team))->toBe(TeamRole::Owner);
});

it('lets one of two owners step down', function () {
    [$team, $owner] = teamOwnedBySomeone();
    addMember($team, TeamRole::Owner);

    $this->actingAs($owner)->put("/teams/{$team->ulid}/members/{$owner->ulid}", ['role' => 'admin'])->assertSessionHasNoErrors();

    expect($owner->roleOn($team))->toBe(TeamRole::Admin);
});

it('lets a developer leave a team and returns them to their personal team', function () {
    [$team] = teamOwnedBySomeone();
    $dev = addMember($team, TeamRole::Developer);
    $dev->forceFill(['current_team_id' => $team->id])->save();

    $this->actingAs($dev)->delete("/teams/{$team->ulid}/members/{$dev->ulid}")->assertRedirect();

    expect($dev->roleOn($team))->toBeNull()
        ->and($dev->fresh()->current_team_id)->toBe($dev->personalTeam()->id);
});

it('does not let a developer remove someone else', function () {
    [$team] = teamOwnedBySomeone();
    $dev = addMember($team, TeamRole::Developer);
    $viewer = addMember($team, TeamRole::Viewer);

    $this->actingAs($dev)->delete("/teams/{$team->ulid}/members/{$viewer->ulid}")->assertForbidden();
});

it('cannot leave your own personal team', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $personal = $user->personalTeam();
    $personal->members()->attach(User::factory()->create()->id, ['role' => TeamRole::Owner->value]);

    $this->actingAs($user)->delete("/teams/{$personal->ulid}/members/{$user->ulid}")->assertForbidden();

    expect($user->roleOn($personal))->toBe(TeamRole::Owner);
});

it("does not let a co-owner change the role of a personal team's owner", function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $personal = $alice->personalTeam();
    $bob = addMember($personal, TeamRole::Owner);

    $this->actingAs($bob)->put("/teams/{$personal->ulid}/members/{$alice->ulid}", ['role' => 'viewer'])
        ->assertForbidden();

    expect($alice->roleOn($personal))->toBe(TeamRole::Owner);
});

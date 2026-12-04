<?php

declare(strict_types=1);

use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(fn () => confirmedIdentity()); // these tests are about other things than the step-up check

/** @return array{0: Team, 1: User} */
function acmeTeam(): array
{
    $owner = User::factory()->withPersonalTeam()->create(['name' => 'Olive Owner']);
    $team = Team::factory()->for($owner, 'owner')->create(['name' => 'Acme']);

    return [$team, $owner];
}

it('renders team settings with members for a viewer but hides management actions', function () {
    [$team] = acmeTeam();
    $viewer = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);

    $this->actingAs($viewer)->get("/teams/{$team->ulid}/settings")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('teams/settings')
            ->where('team.name', 'Acme')
            ->has('members', 2)
            ->where('can.manageMembers', false)
            ->where('can.deleteTeam', false)
            ->where('invitations', []));
});

it('shows pending invitations and management actions to owners', function () {
    [$team, $owner] = acmeTeam();
    TeamInvitation::query()->create([
        'team_id' => $team->id,
        'email' => 'new@example.com',
        'role' => TeamRole::Developer,
        'token_hash' => TeamInvitation::hashToken('x'),
        'expires_at' => now()->addDays(7),
    ]);

    $this->actingAs($owner)->get("/teams/{$team->ulid}/settings")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can.manageMembers', true)
            ->where('can.deleteTeam', true)
            ->has('invitations', 1)
            ->where('invitations.0.email', 'new@example.com')
            ->missing('invitations.0.token_hash')
            ->where('members.0.role', 'owner')
            ->where('roles', ['admin', 'developer', 'operator', 'viewer']));
});

it('hides team settings from non-members', function () {
    [$team] = acmeTeam();

    $this->actingAs(User::factory()->withPersonalTeam()->create())
        ->get("/teams/{$team->ulid}/settings")
        ->assertNotFound();
});

it('renders the create team page', function () {
    $this->actingAs(User::factory()->withPersonalTeam()->create())
        ->get('/teams/create')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('teams/create'));
});

it('renders the accept invitation page without exposing the hash', function () {
    [$team] = acmeTeam();
    $invitation = TeamInvitation::query()->create([
        'team_id' => $team->id,
        'email' => 'new@example.com',
        'role' => TeamRole::Developer,
        'token_hash' => TeamInvitation::hashToken('tok'),
        'expires_at' => now()->addDays(7),
    ]);
    $invitee = User::factory()->withPersonalTeam()->create(['email' => 'new@example.com']);

    $this->actingAs($invitee)->get("/invitations/{$invitation->ulid}?token=tok")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('teams/accept-invitation')
            ->where('invitation.teamName', 'Acme')
            ->where('token', 'tok')
            ->missing('invitation.token_hash'));
});

it('lets an owner delete a team and moves members to their personal teams', function () {
    [$team, $owner] = acmeTeam();
    $dev = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);
    $dev->forceFill(['current_team_id' => $team->id])->save();
    $owner->forceFill(['current_team_id' => $team->id])->save();

    $this->actingAs($owner)->delete("/teams/{$team->ulid}")->assertRedirect('/dashboard');

    expect(Team::query()->find($team->id))->toBeNull()
        ->and($dev->fresh()->current_team_id)->toBe($dev->personalTeam()->id)
        ->and($owner->fresh()->current_team_id)->toBe($owner->personalTeam()->id);
});

it('does not delete personal teams or let admins delete teams', function () {
    [$team, $owner] = acmeTeam();
    $admin = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($admin->id, ['role' => TeamRole::Admin->value]);

    $this->actingAs($admin)->delete("/teams/{$team->ulid}")->assertForbidden();
    $this->actingAs($owner)->delete("/teams/{$owner->personalTeam()->ulid}")->assertForbidden();

    expect(Team::query()->count())->toBe(3); // owner personal, Acme, admin personal
});

it('renders the admin settings page for super admins', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin/settings')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/settings')
            ->where('settings', ['managed' => true, 'ownProvider' => true, 'byo' => true]));
});

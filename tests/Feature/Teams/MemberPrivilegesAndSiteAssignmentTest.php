<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;

it('restricts a member to only their assigned sites across listing and direct access', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    /** @var Team $team */
    $team = $owner->currentTeam;

    $member = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($member->id, ['role' => TeamRole::Developer->value]);

    $server = Server::factory()->ready()->create(['team_id' => $team->id]);
    $assignedApp = Application::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'client-portal',
        'slug' => 'client-portal',
    ]);
    $otherApp = Application::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'internal-admin',
        'slug' => 'internal-admin',
    ]);

    // Owner assigns only `client-portal` to member.
    $this->actingAs($owner)
        ->put(route('teams.members.access', [$team, $member]), [
            'role' => TeamRole::Developer->value,
            'use_custom_permissions' => false,
            'permissions' => [],
            'restrict_to_assigned_sites' => true,
            'assigned_app_ulids' => [$assignedApp->ulid],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Member only sees `client-portal` in /apps.
    $this->actingAs($member)
        ->get('/apps')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('apps/index')
            ->has('apps', 1)
            ->where('apps.0.ulid', $assignedApp->ulid)
            ->where('can.create', false)
        );

    // Member can view assigned site, but is blocked (403) from unassigned site and creating new sites.
    $this->actingAs($member)->get(route('apps.show', $assignedApp))->assertOk();
    $this->actingAs($member)->get(route('apps.show', $otherApp))->assertForbidden();
    $this->actingAs($member)->patch(route('apps.update', $otherApp), ['name' => 'hacked'])->assertForbidden();
    $this->actingAs($member)->get('/apps/create')->assertForbidden();
});

it('applies custom role privileges per member while enforcing site scope', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    /** @var Team $team */
    $team = $owner->currentTeam;

    $viewer = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);

    $server = Server::factory()->ready()->create(['team_id' => $team->id]);
    $assignedApp = Application::factory()->create(['team_id' => $team->id, 'server_id' => $server->id]);
    $unassignedApp = Application::factory()->create(['team_id' => $team->id, 'server_id' => $server->id]);

    // Grant Viewer custom privileges (view_resources + deploy) scoped only to assignedApp.
    $this->actingAs($owner)
        ->put(route('teams.members.access', [$team, $viewer]), [
            'role' => TeamRole::Viewer->value,
            'use_custom_permissions' => true,
            'permissions' => [Permission::ViewResources->value, Permission::Deploy->value],
            'restrict_to_assigned_sites' => true,
            'assigned_app_ulids' => [$assignedApp->ulid],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $viewer->refresh();

    expect(Gate::forUser($viewer)->allows('view', $assignedApp))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('deploy', $assignedApp))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('update', $assignedApp))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('view', $unassignedApp))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('deploy', $unassignedApp))->toBeFalse();
});

it('prevents restricting team owners and prevents non-owners from granting billing or delete permissions', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    /** @var Team $team */
    $team = $owner->currentTeam;

    $admin = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($admin->id, ['role' => TeamRole::Admin->value]);

    $dev = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($dev->id, ['role' => TeamRole::Developer->value]);

    // Admin cannot restrict Owner.
    $this->actingAs($admin)
        ->put(route('teams.members.access', [$team, $owner]), [
            'use_custom_permissions' => true,
            'permissions' => [Permission::ViewResources->value],
            'restrict_to_assigned_sites' => true,
            'assigned_app_ulids' => [],
        ])
        ->assertSessionHasErrors('member');

    // Admin cannot grant owner-only manage_billing permission.
    $this->actingAs($admin)
        ->put(route('teams.members.access', [$team, $dev]), [
            'use_custom_permissions' => true,
            'permissions' => [Permission::ManageBilling->value],
            'restrict_to_assigned_sites' => false,
            'assigned_app_ulids' => [],
        ])
        ->assertSessionHasErrors('permissions.0');
});

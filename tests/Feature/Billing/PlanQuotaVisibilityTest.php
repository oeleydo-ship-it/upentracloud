<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\Plan;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/*
 * The admin plans page (priority support, teams per plan) and the usage a team sees before
 * it adds a database or a custom domain, not only after the add is refused.
 */

beforeEach(function () {
    FakeDns::install();
    FakeSshService::install();
});

function quotaOwner(int $teamId): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($teamId)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $teamId])->save();

    return $owner;
}

function quotaViewer(int $teamId): User
{
    $viewer = User::factory()->create();
    Team::query()->whereKey($teamId)->sole()->members()->attach($viewer, ['role' => 'viewer']);
    $viewer->forceFill(['current_team_id' => $teamId])->save();

    return $viewer;
}

it('lets the admin switch priority support, and keeps it when a request leaves it out', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $pro = Plan::query()->where('slug', 'pro')->firstOrFail();

    $this->actingAs($admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'max_servers' => 15, 'is_active' => true, 'priority_support' => true])
        ->assertSessionHasNoErrors();
    expect($pro->fresh()->priority_support)->toBeTrue();

    $this->actingAs($admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'max_servers' => 15, 'is_active' => true])
        ->assertSessionHasNoErrors();
    expect($pro->fresh()->priority_support)->toBeTrue();

    $this->actingAs($admin)->get('/admin/plans')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('plans.2.slug', 'pro')->where('plans.2.prioritySupport', true));
});

it('shows the admin how many teams are on each plan', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    onBusinessPlan(User::factory()->withPersonalTeam()->create()->ownedTeams()->sole());
    $lifetime = User::factory()->withPersonalTeam()->create()->ownedTeams()->sole();
    $lifetime->forceFill(['lifetime_plan_id' => Plan::query()->where('slug', 'pro')->value('id')])->save();

    $this->actingAs($admin)->get('/admin/plans')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.0.slug', 'free')
            ->where('plans.0.teams', Team::query()->count() - 2)
            ->where('plans.1.teams', 0)
            ->where('plans.2.teams', 1)
            ->where('plans.3.slug', 'business')
            ->where('plans.3.teams', 1));
});

it('shows the database quota on the server page to people who can add databases', function () {
    $server = Server::factory()->create();
    DatabaseInstance::factory()->count(2)->create(['server_id' => $server->id, 'team_id' => $server->team_id]);

    $this->actingAs(quotaOwner($server->team_id))->get("/servers/{$server->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('databaseQuota.used', 2)
            ->where('databaseQuota.limit', 2)
            ->where('databaseQuota.reached', true)
            ->where('databaseQuota.message', 'Your Free plan includes 2 databases. Upgrade to add more.'));

    $this->actingAs(quotaViewer($server->team_id))->get("/servers/{$server->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('databaseQuota', null));
});

it('shows the custom domain quota on the app page to people who can manage domains', function () {
    $app = Application::factory()->create();
    Domain::query()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'one.example.com', 'kind' => 'custom']);

    $this->actingAs(quotaOwner($app->team_id))->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('domainQuota.used', 1)
            ->where('domainQuota.limit', 2)
            ->where('domainQuota.reached', false)
            ->where('domainQuota.nearing', false));

    $this->actingAs(quotaViewer($app->team_id))->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('domainQuota', null));
});

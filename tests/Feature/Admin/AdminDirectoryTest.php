<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Billing\Models\Plan;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create(['created_at' => '2026-01-01 00:00:00']);
});

it('keeps every admin directory page for super admins only', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $target = User::factory()->create();

    foreach (['/admin/users', "/admin/users/{$target->ulid}", '/admin/servers', '/admin/deployments', '/admin/subscriptions', '/admin/logs', '/admin/health'] as $url) {
        $this->actingAs($user)->get($url)->assertForbidden();
    }
    $this->actingAs($user)->post("/admin/users/{$target->ulid}/suspend", ['reason' => 'x'])->assertForbidden();
    $this->actingAs($user)->post("/admin/users/{$target->ulid}/unsuspend")->assertForbidden();

    expect($target->fresh()->suspended_at)->toBeNull();
});

it('lists users newest first with their team count, 50 per page', function () {
    foreach (range(1, 51) as $i) {
        User::factory()->create(['created_at' => Date::parse('2026-02-01')->addMinutes($i)]);
    }
    $newest = User::query()->latest('created_at')->firstOrFail();
    $member = User::query()->whereKeyNot($this->admin->id)->oldest('created_at')->firstOrFail();
    Team::query()->findOrFail($this->admin->current_team_id)->members()->syncWithoutDetaching([$member->id => ['role' => 'developer']]);

    $this->actingAs($this->admin)->get('/admin/users')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/users/index')
        ->has('users.data', 50)
        ->where('users.meta', ['page' => 1, 'lastPage' => 2, 'total' => 52])
        ->where('users.data.0.ulid', $newest->ulid));

    $this->actingAs($this->admin)->get('/admin/users?page=2')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('users.data', 2)
        ->where('users.data.0.ulid', $member->ulid)
        ->where('users.data.0.teams', 1)
        ->where('users.data.1.ulid', $this->admin->ulid)
        ->where('users.data.1.superAdmin', true));
});

it('searches users by name or email, treating % and _ literally', function () {
    $underscore = User::factory()->create(['email' => 'ana_b@x.test']);
    User::factory()->create(['email' => 'anaXb@x.test']);
    $percent = User::factory()->create(['email' => '100%@x.test']);

    $this->actingAs($this->admin)->get('/admin/users?q=ana_b')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('users.data', 1)
        ->where('users.data.0.ulid', $underscore->ulid)
        ->where('filters.q', 'ana_b'));

    $this->actingAs($this->admin)->get('/admin/users?q=%25')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('users.data', 1)
        ->where('users.data.0.ulid', $percent->ulid));
});

it('never sends password or two-factor secrets in user rows', function () {
    $user = User::factory()->create();
    $user->forceFill(['two_factor_secret' => encrypt('SECRETSEED123'), 'two_factor_confirmed_at' => now()])->save();
    $stored = (string) $user->getRawOriginal('two_factor_secret');

    $response = $this->actingAs($this->admin)->get('/admin/users');
    $props = json_encode($response->viewData('page')['props']);

    expect($props)->not->toContain('SECRETSEED123')
        ->not->toContain($stored)
        ->not->toContain('"password"')
        ->not->toContain('two_factor_secret');
    $response->assertInertia(fn (AssertableInertia $page) => $page->where('users.data.0.twoFactor', true));
});

it('lists servers from every team with filters', function () {
    $acme = Team::factory()->create(['name' => 'Acme']);
    $globex = Team::factory()->create(['name' => 'Globex']);
    $managed = Server::factory()->ready()->create(['team_id' => $acme->id, 'mode' => ServerMode::Managed, 'name' => 'web-1']);
    $managed->forceFill(['monthly_cost' => '4.00', 'monthly_cap' => '6.00'])->save();
    $failed = Server::factory()->byo()->create(['team_id' => $globex->id, 'name' => 'old-box', 'status' => ServerStatus::Failed]);

    $this->actingAs($this->admin)->get('/admin/servers')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/servers')
        ->has('servers.data', 2)
        ->has('statuses')
        ->has('modes')
        ->where('managedOverview.count', 1)
        ->where('managedOverview.totalCost', '4.00')
        ->where('managedOverview.totalPrice', '6.00')
        ->where('managedOverview.totalMargin', '2.00')
        ->where('managedOverview.marginPercent', '50.0'));

    $this->actingAs($this->admin)->get('/admin/servers?status=failed')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('servers.data', 1)
        ->where('servers.data.0.ulid', $failed->ulid)
        ->where('servers.data.0.team', ['ulid' => $globex->ulid, 'name' => 'Globex'])
        ->where('servers.data.0.owner', $globex->owner->email)
        ->where('servers.data.0.status', 'failed'));

    $this->actingAs($this->admin)->get('/admin/servers?mode=managed')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('servers.data', 1)
        ->where('servers.data.0.ulid', $managed->ulid)
        ->where('servers.data.0.monthlyCost', '4.00')
        ->where('servers.data.0.monthlyPrice', '6.00')
        ->where('servers.data.0.margin', '2.00')
        ->where('servers.data.0.marginPercent', '50.0'));

    $this->actingAs($this->admin)->get('/admin/servers?q=Acme')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('servers.data', 1)
        ->where('servers.data.0.ulid', $managed->ulid));

    $this->actingAs($this->admin)->get('/admin/servers?status=bogus')->assertSessionHasErrors('status');
});

it('shows deleted servers only when asked for', function () {
    $server = Server::factory()->ready()->create(['team_id' => Team::factory()->create()->id]);
    $server->forceFill(['status' => ServerStatus::Deleted])->save();
    $server->delete();

    $this->actingAs($this->admin)->get('/admin/servers')->assertInertia(fn (AssertableInertia $page) => $page->has('servers.data', 0));
    $this->actingAs($this->admin)->get('/admin/servers?status=deleted')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('servers.data', 1)
        ->where('servers.data.0.ulid', $server->ulid));
});

it('never sends server secrets', function () {
    $server = Server::factory()->ready()->create(['team_id' => Team::factory()->create()->id]);
    $server->forceFill(['agent_token_hash' => 'AGENTHASH123', 'byo_token_hash' => 'BYOHASH123'])->save();
    SshKey::query()->create(['server_id' => $server->id, 'public_key' => 'ssh-ed25519 PUBLICKEY', 'private_key' => 'PRIVATEKEY123', 'fingerprint' => 'SHA256:x']);

    $props = json_encode($this->actingAs($this->admin)->get('/admin/servers')->viewData('page')['props']);

    expect($props)->not->toContain('AGENTHASH123')
        ->not->toContain('BYOHASH123')
        ->not->toContain('PRIVATEKEY123');
});

it('lists deployments from every team, failed ones with their reason', function () {
    $team = Team::factory()->create(['name' => 'Initech']);
    $server = Server::factory()->ready()->create(['team_id' => $team->id, 'name' => 'app-box']);
    $app = Application::factory()->create(['team_id' => $team->id, 'server_id' => $server->id, 'name' => 'Storefront']);
    $failed = Deployment::factory()->create([
        'team_id' => $team->id, 'application_id' => $app->id, 'status' => DeploymentStatus::Failed,
        'failure_reason' => 'Build failed', 'commit_sha' => 'abcdef1234567890', 'branch' => 'main',
        'started_at' => '2026-11-24 10:00:00', 'finished_at' => '2026-11-24 10:01:30',
    ]);
    Deployment::factory()->create(['team_id' => $team->id, 'application_id' => $app->id, 'status' => DeploymentStatus::Completed]);

    $this->actingAs($this->admin)->get('/admin/deployments')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/deployments')
        ->has('deployments.data', 2));

    $this->actingAs($this->admin)->get('/admin/deployments?status=failed')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('deployments.data', 1)
        ->where('deployments.data.0.ulid', $failed->ulid)
        ->where('deployments.data.0.application', 'Storefront')
        ->where('deployments.data.0.server', 'app-box')
        ->where('deployments.data.0.team', 'Initech')
        ->where('deployments.data.0.commit', 'abcdef1')
        ->where('deployments.data.0.failureReason', 'Build failed')
        ->where('deployments.data.0.duration', 90));

    $this->actingAs($this->admin)->get('/admin/deployments?q=Initech')->assertInertia(fn (AssertableInertia $page) => $page->has('deployments.data', 2));
});

it('lists subscriptions with plan, status and dunning', function () {
    Plan::query()->where('slug', 'pro')->update(['stripe_price_id' => 'price_pro']);
    $active = onPlan(Team::factory()->create(['name' => 'Active Co']), 'price_pro');
    $pastDue = onPlan(Team::factory()->create(['name' => 'Late Co']), 'price_pro', 'past_due');
    $dunning = Team::factory()->create(['name' => 'Gone Co']);
    $dunning->forceFill(['dunning_step' => 'grace', 'dunning_reason' => 'no_subscription', 'past_due_since' => '2026-11-20 10:00:00'])->save();
    Team::factory()->create(['name' => 'Never paid']);

    $this->actingAs($this->admin)->get('/admin/subscriptions')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/subscriptions')
        ->has('subscriptions.data', 3)
        ->where('counts', ['active' => 1, 'pastDue' => 1, 'dunning' => 1]));

    $this->actingAs($this->admin)->get('/admin/subscriptions?state=active')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('subscriptions.data', 1)
        ->where('subscriptions.data.0.team', ['ulid' => $active->ulid, 'name' => 'Active Co'])
        ->where('subscriptions.data.0.owner', $active->owner->email)
        ->where('subscriptions.data.0.plan', 'Pro')
        ->where('subscriptions.data.0.status', 'active')
        ->where('subscriptions.data.0.dunning', null));

    $this->actingAs($this->admin)->get('/admin/subscriptions?state=past_due')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('subscriptions.data', 1)
        ->where('subscriptions.data.0.team.ulid', $pastDue->ulid));

    $this->actingAs($this->admin)->get('/admin/subscriptions?state=dunning')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('subscriptions.data', 1)
        ->where('subscriptions.data.0.team.ulid', $dunning->ulid)
        ->where('subscriptions.data.0.plan', 'Free')
        ->where('subscriptions.data.0.status', null)
        ->where('subscriptions.data.0.dunning.step', 'grace')
        ->where('subscriptions.data.0.dunning.reason', 'no_subscription'));

    $this->actingAs($this->admin)->get('/admin/subscriptions?state=bogus')->assertSessionHasErrors('state');
});

it('links to the Stripe customer', function () {
    $team = onPlan(Team::factory()->create(), 'price_free');
    $team->forceFill(['stripe_id' => 'cus_9'])->save();

    $this->actingAs($this->admin)->get('/admin/subscriptions')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('subscriptions.data.0.stripeUrl', 'https://dashboard.stripe.com/customers/cus_9'));
});

it('shows audit logs from every team, filtered by action prefix and team', function () {
    $team = Team::factory()->create(['name' => 'Acme']);
    $actor = User::factory()->create(['email' => 'ops@acme.test']);
    AuditLog::query()->create(['action' => 'billing.plan_edited', 'user_id' => $this->admin->id, 'changes' => ['name' => 'Pro'], 'ip' => '203.0.113.1']);
    AuditLog::query()->create(['action' => 'team.member_role_changed', 'team_id' => $team->id, 'user_id' => $actor->id, 'subject_type' => Team::class, 'subject_id' => $team->id, 'changes' => ['role' => ['developer', 'admin']]]);
    AuditLog::query()->create(['action' => 'billingx.other']);

    $this->actingAs($this->admin)->get('/admin/logs')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/logs')
        ->where('tab', 'audit')
        ->has('rows.data', AuditLog::query()->count())); // includes team.created from the factory

    $this->actingAs($this->admin)->get('/admin/logs?q=billing.')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('rows.data', 1)
        ->where('rows.data.0.action', 'billing.plan_edited')
        ->where('rows.data.0.team', null)
        ->where('rows.data.0.user', $this->admin->email)
        ->where('rows.data.0.changes', ['name' => 'Pro']));

    $this->actingAs($this->admin)->get("/admin/logs?team={$team->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('rows.data', 1)
        ->where('rows.data.0.action', 'team.member_role_changed')
        ->where('rows.data.0.team', 'Acme')
        ->where('rows.data.0.subject', "Team #{$team->id}"));

    $this->actingAs($this->admin)->get('/admin/logs?q=ops@acme')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('rows.data', 1)
        ->where('rows.data.0.user', 'ops@acme.test'));

    $this->actingAs($this->admin)->get('/admin/logs?team=01UNKNOWNTEAM')->assertInertia(fn (AssertableInertia $page) => $page->has('rows.data', 0));
});

it('shows security events, including failed logins without a user', function () {
    $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'hunter2-secret']);
    $this->actingAs($this->admin);

    $this->get('/admin/logs?tab=security')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('tab', 'security')
        ->where('rows.data.0.type', 'login.failed')
        ->where('rows.data.0.user', null)
        ->where('rows.data.0.meta', ['email' => 'nobody@example.com']));

    expect(json_encode($this->get('/admin/logs?tab=security')->viewData('page')['props']))->not->toContain('hunter2-secret');

    $this->get('/admin/logs?tab=other')->assertSessionHasErrors('tab');
});

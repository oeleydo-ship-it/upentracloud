<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

test('dashboard returns team stats, servers and recent deployments', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $server = Server::factory()->create([
        'team_id' => $team->id,
        'status' => ServerStatus::Ready,
        'mode' => ServerMode::Byo,
    ]);

    $app = Application::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'type' => AppType::Laravel,
    ]);

    Deployment::factory()->create([
        'team_id' => $team->id,
        'application_id' => $app->id,
        'status' => DeploymentStatus::Completed,
        'branch' => 'main',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('stats.servers', 1)
            ->where('stats.serversReady', 1)
            ->where('stats.applications', 1)
            ->has('servers', 1)
            ->has('recentDeployments', 1)
        );
});

test('domains overview lists only current team domains', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $server = Server::factory()->create(['team_id' => $team->id]);
    $app = Application::factory()->create(['team_id' => $team->id, 'server_id' => $server->id]);

    Domain::query()->create([
        'team_id' => $team->id,
        'application_id' => $app->id,
        'hostname' => 'app.example.test',
        'kind' => 'custom',
        'verified_at' => now(),
        'certificate_status' => 'issued',
    ]);

    $otherTeam = Team::factory()->create();
    $otherServer = Server::factory()->create(['team_id' => $otherTeam->id]);
    $otherApp = Application::factory()->create(['team_id' => $otherTeam->id, 'server_id' => $otherServer->id]);

    Domain::query()->create([
        'team_id' => $otherTeam->id,
        'application_id' => $otherApp->id,
        'hostname' => 'secret.other.test',
        'kind' => 'custom',
        'certificate_status' => 'none',
    ]);

    $this->actingAs($user)
        ->get(route('domains.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('domains/index')
            ->has('domains', 1)
            ->where('domains.0.hostname', 'app.example.test')
        );
});

test('team audit logs are scoped to team and restricted to owners and admins', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $team = $owner->currentTeam;

    $developer = User::factory()->withPersonalTeam()->create();
    $team->members()->attach($developer->id, ['role' => TeamRole::Developer->value]);
    $developer->forceFill(['current_team_id' => $team->id])->save();

    AuditLog::query()->create([
        'team_id' => $team->id,
        'user_id' => $owner->id,
        'action' => 'server.created',
        'created_at' => now(),
    ]);

    // Platform log (team_id = null) must never appear.
    AuditLog::query()->create([
        'team_id' => null,
        'user_id' => $owner->id,
        'action' => 'admin.user_suspended',
        'created_at' => now(),
    ]);

    $this->actingAs($developer)
        ->get(route('teams.audit-logs.index', $team))
        ->assertForbidden();

    $this->actingAs($owner)
        ->get(route('teams.audit-logs.index', $team))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('teams/audit-logs')
            ->has('logs.data', 2)
            ->where('logs.data.0.action', 'server.created')
        );
});

test('admin search handles array q parameter without 500 and double suspension is rejected', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $target = User::factory()->withPersonalTeam()->create();

    $this->actingAs($admin)
        ->get('/admin/users?q[]=foo')
        ->assertOk();

    $this->actingAs($admin)
        ->post(route('admin.users.suspend', $target), ['reason' => 'Abuse'])
        ->assertRedirect();

    $this->actingAs($admin)
        ->post(route('admin.users.suspend', $target), ['reason' => 'Second reason'])
        ->assertSessionHasErrors('user');

    expect($target->fresh()->suspension_reason)->toBe('Abuse');
});

test('api v1 enforces sanctum abilities and team scoping', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $server = Server::factory()->create(['team_id' => $team->id, 'status' => ServerStatus::Ready]);
    $app = Application::factory()->create(['team_id' => $team->id, 'server_id' => $server->id]);

    Template::query()->create([
        'name' => 'WordPress',
        'slug' => 'wordpress',
        'category' => 'cms',
        'description' => 'CMS',
        'docker_template' => 'services: {}',
        'environment_variables' => [],
        'web_port' => 80,
        'min_ram_mb' => 512,
        'version' => '6.0',
        'is_active' => true,
    ]);

    Sanctum::actingAs($user, ['read']);

    $this->getJson('/api/v1/servers')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/applications')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/templates')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/applications/{$app->ulid}/deploy")->assertForbidden();
    $this->postJson("/api/v1/servers/{$server->ulid}/reboot")->assertForbidden();
});

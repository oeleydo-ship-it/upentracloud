<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Monitoring\Models\ServerMetricRollup;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerEvent;
use App\Domains\Servers\Models\ServerMetric;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Date::setTestNow('2026-11-23 12:00:00');
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->teamId = $this->owner->current_team_id;
});

function dashSample(Server $server, string $at, array $values = []): void
{
    ServerMetric::query()->create([
        'server_id' => $server->id, 'recorded_at' => $at, 'cpu_percent' => 10, 'load1' => 0.1,
        'memory_used_mb' => 500, 'memory_total_mb' => 1000, 'disk_used_gb' => 10, 'disk_total_gb' => 100,
        'net_rx_bytes' => 0, 'net_tx_bytes' => 0, ...$values,
    ]);
}

function dashApp(Server $server, ?DeploymentStatus $status, array $attributes = []): Application
{
    $app = Application::factory()->create(['team_id' => $server->team_id, 'server_id' => $server->id, ...$attributes]);
    if ($status !== null) {
        Deployment::factory()->create(['team_id' => $server->team_id, 'application_id' => $app->id, 'status' => $status]);
    }

    return $app;
}

it('counts servers, app states, databases and this month\'s deployments from real rows', function () {
    $ready = Server::factory()->ready()->create(['team_id' => $this->teamId]);
    Server::factory()->create(['team_id' => $this->teamId, 'status' => ServerStatus::Offline]);
    Server::factory()->create(['team_id' => $this->teamId, 'status' => ServerStatus::Provisioning]);

    dashApp($ready, DeploymentStatus::Completed);
    dashApp($ready, DeploymentStatus::Failed);
    dashApp($ready, DeploymentStatus::Building);
    dashApp($ready, null);
    dashApp($ready, DeploymentStatus::Completed, ['maintenance_mode' => true]);
    DatabaseInstance::factory()->create(['team_id' => $this->teamId, 'server_id' => $ready->id]);

    // Last month's deployment is not counted.
    Date::setTestNow('2026-10-20 12:00:00');
    dashApp($ready, DeploymentStatus::Completed);
    Date::setTestNow('2026-11-23 12:00:00');

    // Another team's resources never show up.
    $other = User::factory()->withPersonalTeam()->create();
    $foreign = Server::factory()->ready()->create(['team_id' => $other->current_team_id]);
    dashApp($foreign, DeploymentStatus::Failed);

    $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('summary.servers', ['total' => 3, 'online' => 1, 'offline' => 1, 'other' => 1])
            ->where('summary.applications', ['total' => 6, 'running' => 2, 'deploying' => 1, 'failed' => 1, 'stopped' => 2])
            ->where('summary.databases', ['total' => 1, 'healthy' => 1, 'unhealthy' => 0])
            ->where('summary.deployments', ['thisMonth' => 4, 'succeeded' => 2, 'failed' => 1])
            ->has('resources', 3 + 6 + 1)
            ->where('health.status', 'critical')
        );
});

it('reports health issues: offline servers, pressure, silent agents and failed deploys', function () {
    $hot = Server::factory()->ready()->create(['team_id' => $this->teamId, 'name' => 'hot']);
    dashSample($hot, '2026-11-23 11:59:30', ['cpu_percent' => 95, 'memory_used_mb' => 950]);
    $quiet = Server::factory()->ready()->create(['team_id' => $this->teamId, 'name' => 'quiet']);
    dashSample($quiet, '2026-11-23 11:00:00');
    dashApp($hot, DeploymentStatus::Failed, ['name' => 'shop']);

    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('health.status', 'degraded')
            ->where('health.issues', fn ($issues) => collect($issues)->pluck('message')->sort()->values()->all() === [
                'hot: CPU at 95%.',
                'hot: Memory at 95%.',
                'quiet: no metrics since 1 hour ago.',
                'shop: last deployment failed.',
            ])
        );

    Server::factory()->create(['team_id' => $this->teamId, 'name' => 'down', 'status' => ServerStatus::Offline]);

    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('health.status', 'critical')
            ->where('health.issues.0.message', 'down is Offline.')
        );
});

it('says empty and healthy only when that is true', function () {
    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('health', ['status' => 'empty', 'issues' => []]));

    $server = Server::factory()->ready()->create(['team_id' => $this->teamId]);
    dashSample($server, '2026-11-23 11:59:30');

    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('health', ['status' => 'healthy', 'issues' => []]));
});

it('merges audit entries, deployments and server events into one feed, newest first', function () {
    AuditLog::query()->delete(); // drop the "team created" entry from setup
    $server = Server::factory()->ready()->create(['team_id' => $this->teamId, 'name' => 'web-1']);
    ServerEvent::query()->forceCreate(['server_id' => $server->id, 'from_status' => 'provisioning', 'to_status' => 'ready', 'created_at' => '2026-11-23 10:00:00']);
    $app = dashApp($server, null, ['name' => 'blog']);
    Deployment::factory()->create(['team_id' => $this->teamId, 'application_id' => $app->id, 'status' => DeploymentStatus::Failed, 'created_at' => '2026-11-23 11:00:00', 'finished_at' => '2026-11-23 11:05:00']);
    AuditLog::query()->create(['team_id' => $this->teamId, 'user_id' => $this->owner->id, 'action' => 'server.tags_updated', 'created_at' => '2026-11-23 11:30:00']);

    // Another team's server event stays out.
    $other = User::factory()->withPersonalTeam()->create();
    $foreign = Server::factory()->ready()->create(['team_id' => $other->current_team_id]);
    ServerEvent::query()->forceCreate(['server_id' => $foreign->id, 'to_status' => 'offline', 'created_at' => '2026-11-23 11:50:00']);

    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('activity', 3)
            ->where('activity.0.title', 'Server tags updated')
            ->where('activity.1.title', 'Deployment Failed: blog')
            ->where('activity.1.tone', 'danger')
            ->where('activity.2.title', 'web-1 is now Ready')
        );
});

it('averages utilization across the team\'s reporting servers and sums network', function () {
    $a = Server::factory()->ready()->create(['team_id' => $this->teamId, 'agent_token_hash' => hash('sha256', 'a')]);
    $b = Server::factory()->ready()->create(['team_id' => $this->teamId, 'agent_token_hash' => hash('sha256', 'b')]);
    foreach ([[$a, 20, 1000], [$b, 60, 3000]] as [$server, $cpu, $rx]) {
        ServerMetricRollup::query()->create([
            'server_id' => $server->id, 'resolution' => '5m', 'bucket_at' => '2026-11-23 11:00:00', 'cpu_avg' => $cpu, 'cpu_max' => $cpu + 10,
            'memory_used_avg_mb' => 500, 'memory_total_mb' => 1000, 'disk_used_gb' => 50, 'disk_total_gb' => 100,
            'net_rx_bps' => $rx, 'net_tx_bps' => 100,
        ]);
    }

    $other = User::factory()->withPersonalTeam()->create();
    $foreign = Server::factory()->ready()->create(['team_id' => $other->current_team_id, 'agent_token_hash' => hash('sha256', 'c')]);
    ServerMetricRollup::query()->create([
        'server_id' => $foreign->id, 'resolution' => '5m', 'bucket_at' => '2026-11-23 11:00:00', 'cpu_avg' => 100, 'cpu_max' => 100,
        'memory_used_avg_mb' => 1000, 'memory_total_mb' => 1000, 'disk_used_gb' => 100, 'disk_total_gb' => 100,
        'net_rx_bps' => 99999, 'net_tx_bps' => 99999,
    ]);

    $this->actingAs($this->owner)->getJson(route('dashboard.utilization', ['range' => '24h']))
        ->assertOk()
        ->assertJsonPath('servers', 2)
        ->assertJsonPath('reporting', 2)
        ->assertJsonCount(1, 'points')
        ->assertJsonPath('points.0.cpu', 40)
        ->assertJsonPath('points.0.cpuMax', 70)
        ->assertJsonPath('points.0.memoryPercent', 50)
        ->assertJsonPath('points.0.rxBps', 4000)
        ->assertJsonPath('points.0.txBps', 200);
});

it('returns no points rather than zeros when no agent has reported', function () {
    Server::factory()->ready()->create(['team_id' => $this->teamId, 'agent_token_hash' => hash('sha256', 'a')]);

    $this->actingAs($this->owner)->getJson(route('dashboard.utilization', ['range' => '1h']))
        ->assertOk()
        ->assertJsonPath('reporting', 0)
        ->assertJsonCount(0, 'points');
});

it('rejects unknown utilization ranges and guests', function () {
    $this->actingAs($this->owner)->getJson(route('dashboard.utilization', ['range' => '1y']))->assertUnprocessable();
    auth()->logout();
    $this->getJson(route('dashboard.utilization', ['range' => '1h']))->assertUnauthorized();
});

it('lets a viewer see the dashboard of their team', function () {
    $server = Server::factory()->ready()->create(['team_id' => $this->teamId]);
    $viewer = serverMember($server, TeamRole::Viewer);

    $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('summary.servers.total', 1));
});

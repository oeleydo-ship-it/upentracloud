<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $this->server->forceFill([
        'service_status' => ['nginx' => 'active', 'mysql' => 'failed'],
        'crontab_out_of_sync_at' => now(),
        'agent_token_hash' => hash('sha256', 'x'),
    ])->save();
    $this->db = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop']);
    $this->user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app', 'password' => 'NEVER-SHOWN-PASSWORD']);
    $this->user->databases()->attach($this->db);
    $this->shopApp = Application::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'Shop']);
    Application::factory()->type(AppType::Node)->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'Api']);
    CronJob::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'application_id' => $this->shopApp->id, 'expression' => '*/5 * * * *', 'command' => 'php report.php']);
    Worker::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'command' => 'php artisan queue:work', 'processes' => 2]);
});

it('gives the server page its databases, cron jobs, workers and service state', function () {
    $this->actingAs($this->owner)->get("/servers/{$this->server->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('servers/show')
        ->where('server.serviceStatus', ['mysql' => 'failed', 'nginx' => 'active'])
        ->where('server.hasAgent', true)
        ->where('server.postgresInstalled', false)
        ->where('server.crontabOutOfSync', true)
        ->where('server.workersOutOfSync', false)
        ->where('databases.0', ['ulid' => $this->db->ulid, 'name' => 'shop', 'engine' => 'mysql', 'engineLabel' => 'MySQL', 'host' => '127.0.0.1', 'port' => 3306, 'users' => ['shop_app'], 'connectedApps' => []])
        ->where('databaseUsers.0', ['ulid' => $this->user->ulid, 'username' => 'shop_app', 'engine' => 'mysql', 'databases' => [$this->db->ulid]])
        ->where('cronJobs.0.expression', '*/5 * * * *')
        ->where('cronJobs.0.appName', 'Shop')
        ->where('workers.0.processes', 2)
        ->where('cronPresets.daily', '0 0 * * *')
        ->where('laravelApps', [['ulid' => $this->shopApp->ulid, 'name' => 'Shop', 'hasScheduler' => true]])
        ->where('can.manage', true)
        ->where('can.manageDatabases', true));
});

it('never sends database passwords to the page, even to owners', function () {
    $html = $this->actingAs($this->owner)->get("/servers/{$this->server->ulid}")->getContent();

    expect($html)->not->toContain('NEVER-SHOWN-PASSWORD');
});

it('shows viewers everything but lets them change nothing', function () {
    $this->actingAs(serverMember($this->server, TeamRole::Viewer))->get("/servers/{$this->server->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('databases', 1)->has('cronJobs', 1)->has('workers', 1)
        ->where('can.manage', false)->where('can.manageDatabases', false));
});

it('lists the team databases across servers on the databases page', function () {
    $other = Server::factory()->ready()->create(['team_id' => $this->server->team_id, 'name' => 'db-2']);
    DatabaseInstance::factory()->create(['server_id' => $other->id, 'team_id' => $other->team_id, 'name' => 'blog', 'engine' => DatabaseEngine::PostgreSql]);
    DatabaseInstance::factory()->create(['name' => 'not_ours']);

    $this->actingAs($this->owner)->get('/databases')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('databases/index')
        ->has('databases', 2)
        ->where('databases.0.name', 'blog')
        ->where('databases.0.serverName', 'db-2')
        ->where('databases.0.port', 5432)
        ->where('databases.1.name', 'shop'));
});

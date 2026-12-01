<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Monitoring\Logs\LogFilters;
use App\Domains\Monitoring\Logs\LogReader;
use App\Domains\Monitoring\Logs\LogTarget;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Scheduling\Services\ProcessInspector;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'name' => 'web-1']);
});

function logCommand(LogTarget $target, LogFilters $filters): string
{
    return app(LogReader::class)->command($target, $filters)[0];
}

/* ------------------------------------------------------------- commands */

it('builds file pipelines with since, level and quoted search', function () {
    $cmd = logCommand(LogTarget::server('nginx_error'), new LogFilters(100, 'error', "x' ; rm -rf / #", CarbonImmutable::parse('2026-11-30 10:00')));

    expect($cmd)->toContain("tail -n 5000 '/var/log/nginx/error.log'")
        ->toContain("awk -v s='2026-11-30 10:00:00'")
        ->toContain("grep -E -i 'emerg|alert|crit|error")
        ->toContain("grep -F -i -- 'x'\\'' ; rm -rf / #'")
        ->toEndWith('tail -n 100');
});

it('uses journalctl priorities and since for journal sources', function () {
    $cmd = logCommand(LogTarget::server('docker'), new LogFilters(200, 'warning', '', CarbonImmutable::parse('2026-11-30 08:30')));

    expect($cmd)->toStartWith('journalctl --no-pager -o short-iso -n 5000')
        ->toContain("-u 'docker'")
        ->toContain('-p warning')
        ->toContain("--since '2026-11-30 08:30:00'")
        ->not->toContain('grep -E');
});

it('ignores since for files without timestamps and reads app, container and worker logs', function () {
    expect(logCommand(LogTarget::server('nginx_access'), new LogFilters(since: CarbonImmutable::now())))->not->toContain('awk');

    $laravel = Application::factory()->type(AppType::Laravel)->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'slug' => 'shop']);
    expect(logCommand(LogTarget::app($laravel, 'app'), new LogFilters))->toContain("'/home/upentra/apps/shop/shared/storage/logs/laravel.log'")
        ->and(logCommand(LogTarget::app($laravel, 'app_nginx_error'), new LogFilters))->toContain("'/var/log/nginx/upentra-shop.error.log'");

    $docker = Application::factory()->type(AppType::Docker)->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'slug' => 'n8n']);
    expect(logCommand(LogTarget::app($docker, 'app'), new LogFilters(since: CarbonImmutable::parse('2026-11-30 09:00'))))
        ->toContain("docker ps -a --filter 'label=com.docker.compose.project=n8n-")
        ->toContain("--since '2026-11-30T09:00:00'");

    $worker = Worker::factory()->create(['server_id' => $this->server->id]);
    expect(logCommand(LogTarget::worker($worker), new LogFilters))->toContain("'/home/upentra/.upentra/workers/{$worker->id}.log'");
});

/* ------------------------------------------------------------- endpoint */

it('reads a log for team members and passes the filters through', function () {
    $this->ssh->respondTo('/nginx\/error\.log/', new CommandResult(0, "2026/11/30 10:06:00 [error] boom\n", false));

    $this->actingAs($this->owner)->getJson(route('logs.read', [
        'server' => $this->server->ulid, 'source' => 'nginx_error', 'level' => 'error', 'q' => 'boom', 'since' => '2026-11-30T10:00', 'lines' => 100,
    ]))->assertOk()
        ->assertJsonPath('content', "2026/11/30 10:06:00 [error] boom\n")
        ->assertJsonPath('supportsSince', true)
        ->assertJsonPath('truncated', false);

    $this->ssh->assertRan("grep -F -i -- 'boom'");
    $this->ssh->assertRan("awk -v s='2026-11-30 10:00:00'");
});

it('keeps other teams out and rejects unknown sources and mismatched apps', function () {
    $this->actingAs($this->owner)->getJson(route('logs.read', ['server' => $this->server->ulid, 'source' => 'not_a_log']))->assertStatus(422);
    $this->actingAs($this->owner)->getJson(route('logs.read', ['server' => $this->server->ulid, 'source' => 'system', 'since' => 'yesterday']))->assertUnprocessable();

    $otherServer = Server::factory()->ready()->create(['team_id' => $this->server->team_id]);
    $app = Application::factory()->type(AppType::Laravel)->create(['server_id' => $otherServer->id, 'team_id' => $this->server->team_id]);
    $this->actingAs($this->owner)->getJson(route('logs.read', ['server' => $this->server->ulid, 'app' => $app->ulid, 'source' => 'app']))->assertNotFound();

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->getJson(route('logs.read', ['server' => $this->server->ulid, 'source' => 'system']))->assertNotFound();

    expect($this->ssh->commands)->toBeEmpty();
});

it('lets viewers read logs and explains servers that are not ready', function () {
    $viewer = serverMember($this->server, TeamRole::Viewer);
    $this->actingAs($viewer)->getJson(route('logs.read', ['server' => $this->server->ulid, 'source' => 'system']))->assertOk();

    $this->server->forceFill(['status' => ServerStatus::Offline])->save();
    $this->actingAs($viewer)->getJson(route('logs.read', ['server' => $this->server->ulid, 'source' => 'system']))
        ->assertStatus(422)->assertJsonPath('error', "web-1 is not ready, so its logs can't be read.");
});

it('renders the logs page with the team\'s servers, apps and workers', function () {
    Worker::factory()->create(['server_id' => $this->server->id, 'command' => 'php artisan horizon']);
    Server::factory()->ready()->create(); // another team's

    $this->actingAs($this->owner)->get(route('logs.index', ['server' => $this->server->ulid]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('logs/index')
            ->has('servers', 1)
            ->has('workers', 1)
            ->where('workers.0.kind', 'horizon')
            ->where('initial.server', $this->server->ulid)
            ->has('serverSources', count(LogReader::SERVER_SOURCES)));
});

/* ------------------------------------------------------------ processes */

it('parses supervisor states, pids and uptimes per worker process', function () {
    $a = Worker::factory()->create(['server_id' => $this->server->id, 'processes' => 2]);
    $b = Worker::factory()->create(['server_id' => $this->server->id, 'command' => 'php artisan reverb:start --port=8080']);
    $this->ssh->respondTo('/supervisorctl status/', new CommandResult(3, implode("\n", [
        "upentra-worker-{$a->id}:upentra-worker-{$a->id}_00   RUNNING   pid 4242, uptime 1:02:03",
        "upentra-worker-{$a->id}:upentra-worker-{$a->id}_01   RUNNING   pid 4243, uptime 2 days, 3:04:05",
        "upentra-worker-{$b->id}:upentra-worker-{$b->id}_00   FATAL     Exited too quickly (process log may have details)",
        '',
    ]), false));
    $this->ssh->respondTo('/^ps -eo/', new CommandResult(0, "  4242 upentra  12.5  3.1   3723 php artisan queue:work\n     1 root      0.0  0.1 900000 /sbin/init\n", false));

    $this->actingAs($this->owner)->getJson(route('servers.processes', $this->server->ulid))->assertOk()
        ->assertJsonPath("workers.{$a->ulid}.state", 'running')
        ->assertJsonPath("workers.{$a->ulid}.processes.0.pid", 4242)
        ->assertJsonPath("workers.{$a->ulid}.processes.1.uptime", '2 days, 3:04:05')
        ->assertJsonPath("workers.{$b->ulid}.state", 'fatal')
        ->assertJsonPath("workers.{$b->ulid}.processes.0.detail", 'Exited too quickly (process log may have details)')
        ->assertJsonPath('top.0.cpu', 12.5)
        ->assertJsonPath('top.0.command', 'php artisan queue:work')
        ->assertJsonPath('top.1.elapsedSeconds', 900000);

    expect(ProcessInspector::kind($b))->toBe('reverb');
});

it('lists workers on the processes page and keeps other teams out of server processes', function () {
    Worker::factory()->create(['server_id' => $this->server->id]);

    $this->actingAs($this->owner)->get(route('processes.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('processes/index')
            ->has('workers', 1)->where('workers.0.kind', 'queue')->where('canManage', true));

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->getJson(route('servers.processes', $this->server->ulid))->assertNotFound();
});

<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Events\ServerCameOnline;
use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Monitoring\Jobs\CheckHeartbeats;
use App\Domains\Monitoring\Jobs\ProbeServer;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Services\ServerHealthAlerts;
use App\Domains\Notifications\Models\InboxNotice;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\ServerPresenter;
use App\Domains\Servers\Services\MemoryProbe;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Event::fake([ServerWentOffline::class, ServerCameOnline::class]);
    Date::setTestNow('2026-12-02 12:00:00');
    CheckHeartbeats::recordIngest();
    Sleep::fake();
});

/** /proc/meminfo lines as the probe reads them, sizes in MB. */
function meminfo(int $total, int $available, int $swapTotal = 0, int $swapFree = 0): CommandResult
{
    $kb = fn (int $mb) => $mb * 1024;

    return new CommandResult(0, sprintf(
        "MemTotal:       %d kB\nMemAvailable:   %d kB\nSwapTotal:      %d kB\nSwapFree:       %d kB\n",
        $kb($total), $kb($available), $kb($swapTotal), $kb($swapFree),
    ), false);
}

/** A ready server with an agent quiet for $secondsAgo, in its status for 10 minutes. */
function quietServer(int $secondsAgo = 400, array $attributes = []): Server
{
    $server = Server::factory()->ready()->create($attributes);
    $server->forceFill(['agent_token_hash' => hash('sha256', 'x'), 'last_seen_at' => now()->subSeconds($secondsAgo)])->save();
    DB::table('servers')->where('id', $server->id)->update(['updated_at' => now()->subMinutes(10)]);

    return $server->fresh();
}

function unreachableServer(): Server
{
    $server = quietServer(900);
    $server->transitionTo(ServerStatus::Offline, 'Not responding');
    $server->forceFill(['unreachable_since' => now()->subMinutes(10)])->save();

    return $server->fresh();
}

function runningDeployOn(Server $server): Deployment
{
    $app = Application::factory()->type(AppType::Laravel)->create(['team_id' => $server->team_id, 'server_id' => $server->id]);

    return Deployment::factory()->create(['application_id' => $app->id, 'status' => DeploymentStatus::Building]);
}

it('keeps a quiet server ready when it still answers SSH, and restarts its agent timer', function () {
    $ssh = FakeSshService::install()->respondTo('/meminfo/', meminfo(2048, 1200, 1024, 1024));
    $server = quietServer();

    foreach (range(1, 5) as $_) {
        (new CheckHeartbeats)->handle();
    }

    expect($server->fresh()->status)->toBe(ServerStatus::Ready);
    $ssh->assertRan('systemctl restart upentra-agent.timer');
    Event::assertNotDispatched(ServerWentOffline::class);
});

it('warns the team when a quiet server is almost out of memory', function () {
    FakeSshService::install()->respondTo('/meminfo/', meminfo(1024, 60, 0, 0));
    $server = quietServer();

    (new CheckHeartbeats)->handle();

    $alert = Alert::withoutTeamScope()->where('fingerprint', "memory:{$server->id}")->sole();
    expect($server->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($alert->type)->toBe(Alert::TYPE_MEMORY)
        ->and($alert->severity)->toBe(AlertSeverity::Critical)
        ->and($alert->title)->toBe("{$server->name} is out of memory")
        ->and($alert->message)->toContain('60 MB of 1 GB RAM, no swap')
        ->and($alert->last_notified_at)->not->toBeNull()
        ->and(InboxNotice::withoutTeamScope()->where('team_id', $server->team_id)->where('title', "{$server->name} is out of memory")->exists())->toBeTrue();
});

it('never marks a server offline while an app is installing on it, and says it is not responding once', function () {
    FakeSshService::install()->failConnections();
    $server = quietServer();
    runningDeployOn($server);

    foreach (range(1, 6) as $_) {
        (new CheckHeartbeats)->handle();
    }

    $alert = Alert::withoutTeamScope()->where('fingerprint', "unresponsive:{$server->id}")->sole();
    expect($server->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($alert->title)->toBe("{$server->name} isn't responding")
        ->and($alert->occurrences)->toBe(6)
        ->and(InboxNotice::withoutTeamScope()->where('title', "{$server->name} isn't responding")->count())->toBeGreaterThan(0);
    Event::assertNotDispatched(ServerWentOffline::class);
});

it('retries SSH with backoff within one check', function () {
    FakeSshService::install()->failConnections();
    $server = quietServer();

    (new ProbeServer($server->id))->handle(app(MemoryProbe::class), app(ServerHealthAlerts::class));

    Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(15)->seconds()]);
});

it('reconnects an offline server automatically when SSH answers again, and tells the team', function () {
    FakeSshService::install()->respondTo('/meminfo/', meminfo(2048, 1500, 1024, 1024));
    $server = unreachableServer();

    (new CheckHeartbeats)->handle();

    $fresh = $server->fresh();
    expect($fresh->status)->toBe(ServerStatus::Ready)
        ->and($fresh->unreachable_since)->toBeNull()
        ->and($fresh->last_seen_at?->toDateTimeString())->toBe('2026-12-02 12:00:00')
        ->and($server->events()->latest('id')->value('message'))->toBe('Reconnected over SSH');
    Event::assertDispatchedTimes(ServerCameOnline::class, 1);
});

it('backs off between reconnect attempts while a server stays down', function () {
    FakeSshService::install()->failConnections();
    $server = unreachableServer();

    (new CheckHeartbeats)->handle(); // fails: next try in 2 minutes

    Queue::fake();
    Date::setTestNow(now()->addMinute());
    (new CheckHeartbeats)->handle();
    Queue::assertNotPushed(ProbeServer::class);

    Date::setTestNow(now()->addMinutes(2));
    (new CheckHeartbeats)->handle();
    Queue::assertPushed(ProbeServer::class, fn (ProbeServer $job) => $job->serverId === $server->id);
    expect($server->fresh()->status)->toBe(ServerStatus::Offline);
});

it('never probes a server powered off in the panel', function () {
    Queue::fake();
    $server = quietServer(10);
    $server->transitionTo(ServerStatus::Offline, 'Powered off');

    (new CheckHeartbeats)->handle();

    Queue::assertNotPushed(ProbeServer::class);
});

it('labels a server offline for missing heartbeats as reconnecting, not powered off', function () {
    $server = unreachableServer();

    expect(app(ServerPresenter::class)->summary($server)['statusStepText'])->toBe('Not responding — reconnecting automatically');
    $server->forceFill(['unreachable_since' => null])->save();
    expect(app(ServerPresenter::class)->summary($server)['statusStepText'])->toBe('Powered off');
});

it('does not start an install on a server that is almost out of memory, and tells the team', function () {
    $ssh = FakeSshService::install()->respondTo('/meminfo/', meminfo(1024, 120, 1024, 40));
    $app = Application::factory()->type(AppType::Laravel)->create();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_reason)->toContain('has only 160 MB of memory free')
        ->and($deployment->failure_reason)->toContain('nothing was installed')
        ->and($app->server->fresh()->status)->toBe(ServerStatus::Ready)
        ->and($ssh->scripts)->toBe([])
        ->and(Alert::withoutTeamScope()->where('fingerprint', "memory:{$app->server_id}")->value('severity'))->toBe(AlertSeverity::Critical);
});

it('adds a swap file before installing on a small server without swap', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/swapon --show/', new CommandResult(0, "::swap:: added\n", false))
        ->respondTo('/meminfo/', meminfo(1024, 500, 0, 0));
    $app = Application::factory()->type(AppType::Laravel)->create();

    app(QueueDeployment::class)->handle($app, 'manual');

    $ssh->assertRan('/swapfile');
    expect(Alert::withoutTeamScope()->where('fingerprint', "memory:{$app->server_id}")->value('severity'))->toBe(AlertSeverity::Warning);
});

it('fails the install but keeps the server ready when the SSH session drops mid-install', function () {
    Queue::fake([ProbeServer::class]);
    $ssh = FakeSshService::install()->failScriptsMatching('/./');
    $app = Application::factory()->type(AppType::Laravel)->create();

    $deployment = app(QueueDeployment::class)->handle($app, 'manual');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toContain('Lost the connection to the server')
        ->and($deployment->fresh()->failure_reason)->toContain('Upentra keeps checking it')
        ->and($app->server->fresh()->status)->toBe(ServerStatus::Ready);
    Queue::assertPushed(ProbeServer::class, fn (ProbeServer $job) => $job->serverId === $app->server_id);
    Event::assertNotDispatched(ServerWentOffline::class);
});

it('recognises a step killed by the OOM killer', function () {
    expect(DeploymentContext::killedForMemory(new CommandResult(137, '', false)))->toBeTrue()
        ->and(DeploymentContext::killedForMemory(new CommandResult(1, "Step 4/9 : RUN npm ci\nKilled\n", false)))->toBeTrue()
        ->and(DeploymentContext::killedForMemory(new CommandResult(1, 'npm ERR! missing script: build', false)))->toBeFalse();
});

it('parses meminfo into megabytes', function () {
    expect(MemoryProbe::parse(meminfo(2048, 512, 1024, 256)->output))
        ->toBe(['total' => 2048, 'available' => 512, 'swapTotal' => 1024, 'swapFree' => 256, 'free' => 768])
        ->and(MemoryProbe::parse('garbage'))->toBeNull();
});

it('grows swap to RAM size before a deploy on a 2 GB server with no swap', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/df -BM --output=avail/', new CommandResult(0, "20000\n", false))
        ->respondTo('/meminfo/', meminfo(2048, 1100, 0, 0));
    $app = Application::factory()->type(AppType::Laravel)->create();

    app(QueueDeployment::class)->handle($app, 'manual');

    $ssh->assertRan('GROW=2048');
    $ssh->assertRan('vm.swappiness=10');
});

it('caps grown swap at a quarter of the free disk', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/df -BM --output=avail/', new CommandResult(0, "4000\n", false))
        ->respondTo('/meminfo/', meminfo(2048, 1100, 0, 0));
    $app = Application::factory()->type(AppType::Laravel)->create();

    app(QueueDeployment::class)->handle($app, 'manual');

    $ssh->assertRan('GROW=1000');
});

it('only adds the swap that is missing', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/df -BM --output=avail/', new CommandResult(0, "20000\n", false))
        ->respondTo('/meminfo/', meminfo(2048, 1100, 512, 512));
    $app = Application::factory()->type(AppType::Laravel)->create();

    app(QueueDeployment::class)->handle($app, 'manual');

    $ssh->assertRan('GROW=1536');
});

it('does not grow swap on a 4 GB server', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/df -BM --output=avail/', new CommandResult(0, "20000\n", false))
        ->respondTo('/meminfo/', meminfo(4096, 3000, 0, 0));
    $app = Application::factory()->type(AppType::Laravel)->create();

    app(QueueDeployment::class)->handle($app, 'manual');

    expect(collect($ssh->commands)->contains(fn (array $c) => str_contains($c['command'], 'GROW=')))->toBeFalse();
});

it('grows swap at most once a day per server', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/df -BM --output=avail/', new CommandResult(0, "20000\n", false))
        ->respondTo('/meminfo/', meminfo(2048, 1100, 0, 0));
    $app = Application::factory()->type(AppType::Laravel)->create();

    app(QueueDeployment::class)->handle($app, 'manual');
    app(QueueDeployment::class)->handle($app, 'manual');

    expect(collect($ssh->commands)->filter(fn (array $c) => str_contains($c['command'], 'GROW='))->count())->toBe(1);
});

it('does not grow swap for a rollback', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/df -BM --output=avail/', new CommandResult(0, "20000\n", false))
        ->respondTo('/meminfo/', meminfo(2048, 1100, 0, 0));
    $app = Application::factory()->type(AppType::Laravel)->create();
    $previous = Deployment::factory()->for($app, 'application')->create(['status' => DeploymentStatus::Completed, 'release_path' => '/home/upentra/x/releases/old']);

    app(QueueDeployment::class)->handle($app, 'rollback', rollbackOf: $previous);

    expect(collect($ssh->commands)->contains(fn (array $c) => str_contains($c['command'], 'GROW=')))->toBeFalse();
});

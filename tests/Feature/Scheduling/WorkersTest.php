<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Scheduling\Actions\SyncWorkers;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Scheduling\Services\WorkerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    confirmedIdentity();
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
});

function workerScripts(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

function workerOn(Server $server, array $attributes = []): Worker
{
    return Worker::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id, ...$attributes]);
}

it('writes a Supervisor program per worker and reloads Supervisor', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers", [
        'command' => 'node worker.js --label=50%', 'processes' => 3,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $worker = Worker::withoutTeamScope()->sole();
    expect(SyncWorkers::ini($worker))->toBe(implode("\n", [
        "[program:upentra-worker-{$worker->id}]",
        'command=node worker.js --label=50%%',
        'directory=/home/upentra',
        'user=upentra',
        'umask=002',
        'environment=HOME="/home/upentra",USER="upentra"',
        'numprocs=3',
        'process_name=%(program_name)s_%(process_num)02d',
        'autostart=true',
        'autorestart=true',
        'stopasgroup=true',
        'killasgroup=true',
        'stopwaitsecs=3600',
        'redirect_stderr=true',
        "stdout_logfile=/home/upentra/.upentra/workers/{$worker->id}.log",
        'stdout_logfile_maxbytes=10MB',
        'stdout_logfile_backups=3',
    ])."\n")
        ->and(workerScripts($this->ssh))->toContain(SyncWorkers::ini($worker))
        ->toContain('supervisorctl reread')->toContain('supervisorctl update')
        ->and(ServerTask::query()->value('name'))->toBe('Update queue workers')
        ->and(AuditLog::query()->where('action', 'worker.created')->exists())->toBeTrue();
});

it('runs the Laravel queue preset in the app current folder', function () {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'slug' => 'shop']);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers", ['queue_for' => $app->ulid, 'processes' => 2])
        ->assertSessionHasNoErrors();

    $worker = Worker::withoutTeamScope()->sole();
    expect($worker->command)->toBe('php artisan queue:work --sleep=3 --tries=3 --max-time=3600')
        ->and($worker->directory)->toBe('/home/upentra/apps/shop/current')
        ->and($worker->application_id)->toBe($app->id)
        ->and($worker->processes)->toBe(2);
});

it('only offers the queue preset for Laravel apps on this server', function () {
    $node = Application::factory()->type(AppType::Node)->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id]);
    $elsewhere = Application::factory()->create(['team_id' => $this->server->team_id]);

    foreach ([$node, $elsewhere] as $app) {
        $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers", ['queue_for' => $app->ulid, 'processes' => 1])
            ->assertSessionHasErrors(['queue_for' => 'Choose a Laravel app on this server.']);
    }
});

it('runs a custom command in a chosen app folder', function () {
    $app = Application::factory()->type(AppType::Node)->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'slug' => 'api']);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers", ['command' => 'node queue.js', 'application' => $app->ulid, 'processes' => 1])
        ->assertSessionHasNoErrors();

    expect(Worker::withoutTeamScope()->sole()->directory)->toBe('/home/upentra/apps/api/current');
});

it('refuses commands that would break the Supervisor file and out-of-range process counts', function (array $input, string $field) {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers", [...['command' => 'php run.php', 'processes' => 1], ...$input])
        ->assertSessionHasErrors($field);

    expect(Worker::withoutTeamScope()->count())->toBe(0)->and($this->ssh->scripts)->toBe([]);
})->with([
    'newline' => [['command' => "php run.php\nuser=root"], 'command'],
    'carriage return' => [['command' => "php run.php\r[program:x]"], 'command'],
    'inline comment' => [['command' => 'php run.php ; rm -rf /'], 'command'],
    'empty' => [['command' => ''], 'command'],
    'too long' => [['command' => str_repeat('a', 1001)], 'command'],
    'zero processes' => [['processes' => 0], 'processes'],
    'eleven processes' => [['processes' => 11], 'processes'],
]);

it('removes the program of a deleted worker and keeps the rest', function () {
    $keep = workerOn($this->server);
    $gone = workerOn($this->server);

    $this->actingAs($this->owner)->delete("/servers/{$this->server->ulid}/workers/{$gone->ulid}")->assertSessionHasNoErrors();

    expect(Worker::withoutTeamScope()->pluck('id')->all())->toBe([$keep->id])
        ->and(workerScripts($this->ssh))->toContain(SyncWorkers::ini($keep))
        ->not->toContain("[program:upentra-worker-{$gone->id}]");
});

it('deletes stale program files on the server and keeps others', function () {
    $keep = workerOn($this->server);
    $dir = sys_get_temp_dir().'/sup-'.uniqid();
    mkdir("{$dir}/conf.d", 0755, true);
    mkdir("{$dir}/bin");
    file_put_contents("{$dir}/conf.d/upentra-worker-999.conf", "[program:upentra-worker-999]\n");
    file_put_contents("{$dir}/conf.d/my-own.conf", "[program:mine]\n");
    file_put_contents("{$dir}/bin/supervisorctl", "#!/bin/bash\necho \"supervisorctl \$*\"\n");
    file_put_contents("{$dir}/bin/install", "#!/bin/bash\nexit 0\n");
    chmod("{$dir}/bin/supervisorctl", 0755);
    chmod("{$dir}/bin/install", 0755);
    $script = app(ScriptRenderer::class)->render('scheduling.sync-workers', [...SyncWorkers::scriptData($this->server), 'confDir' => "{$dir}/conf.d"]);
    file_put_contents("{$dir}/sync.sh", $script);

    $result = Process::env(['PATH' => "{$dir}/bin:".getenv('PATH')])->run(['bash', "{$dir}/sync.sh"]);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(file_exists("{$dir}/conf.d/upentra-worker-999.conf"))->toBeFalse()
        ->and(file_get_contents("{$dir}/conf.d/my-own.conf"))->toBe("[program:mine]\n")
        ->and(file_get_contents("{$dir}/conf.d/upentra-worker-{$keep->id}.conf"))->toBe(SyncWorkers::ini($keep))
        ->and($result->output())->toContain('supervisorctl update');

    // With no workers left, every Upentra program file goes.
    Worker::withoutTeamScope()->delete();
    file_put_contents("{$dir}/sync.sh", app(ScriptRenderer::class)->render('scheduling.sync-workers', [...SyncWorkers::scriptData($this->server), 'confDir' => "{$dir}/conf.d"]));
    expect(Process::env(['PATH' => "{$dir}/bin:".getenv('PATH')])->run(['bash', "{$dir}/sync.sh"])->successful())->toBeTrue()
        ->and(glob("{$dir}/conf.d/upentra-worker-*.conf"))->toBe([]);
})->skipOnWindows();

it('keeps the change and offers a retry when Supervisor can not be updated', function () {
    $this->ssh->respondTo('/supervisorctl update/', new CommandResult(2, "error\n", false));

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers", ['command' => 'php run.php', 'processes' => 1])
        ->assertSessionHasNoErrors();
    expect(Worker::withoutTeamScope()->count())->toBe(1)
        ->and($this->server->fresh()->workers_out_of_sync_at)->not->toBeNull();

    $this->ssh->clearResponses();
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers/sync")->assertSessionHasNoErrors();
    expect($this->server->fresh()->workers_out_of_sync_at)->toBeNull();
});

it('starts, stops and restarts a worker program group', function (string $action) {
    $worker = workerOn($this->server);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/workers/{$worker->ulid}/{$action}")->assertSessionHasNoErrors();

    expect(workerScripts($this->ssh))->toContain("supervisorctl {$action} 'upentra-worker-{$worker->id}:*'")
        ->and(AuditLog::query()->where('action', "worker.{$action}")->exists())->toBeTrue();
})->with(['start', 'stop', 'restart']);

it('parses Supervisor status into one state per worker', function () {
    $running = workerOn($this->server);
    $mixed = workerOn($this->server);
    $stopped = workerOn($this->server);
    $fatal = workerOn($this->server);
    $missing = workerOn($this->server);

    $output = implode("\n", [
        "upentra-worker-{$running->id}:upentra-worker-{$running->id}_00   RUNNING   pid 101, uptime 0:10:00",
        "upentra-worker-{$running->id}:upentra-worker-{$running->id}_01   RUNNING   pid 102, uptime 0:10:00",
        "upentra-worker-{$mixed->id}:upentra-worker-{$mixed->id}_00   RUNNING   pid 103, uptime 0:00:01",
        "upentra-worker-{$mixed->id}:upentra-worker-{$mixed->id}_01   STARTING",
        "upentra-worker-{$stopped->id}:upentra-worker-{$stopped->id}_00   STOPPED   Nov 23 10:00 AM",
        "upentra-worker-{$fatal->id}:upentra-worker-{$fatal->id}_00   FATAL     Exited too quickly",
        'mine:mine_00   RUNNING   pid 5, uptime 1 day',
    ]);

    expect(WorkerStatus::parse($output, collect([$running, $mixed, $stopped, $fatal, $missing])))->toBe([
        $running->ulid => 'running',
        $mixed->ulid => 'starting',
        $stopped->ulid => 'stopped',
        $fatal->ulid => 'fatal',
        $missing->ulid => 'unknown',
    ]);
});

it('reports live status as JSON and unknown when the server can not be reached', function () {
    $worker = workerOn($this->server);
    $this->ssh->respondTo('/supervisorctl status/', new CommandResult(0, "upentra-worker-{$worker->id}:upentra-worker-{$worker->id}_00   RUNNING   pid 1, uptime 0:01:00\n", false));

    $this->actingAs($this->owner)->getJson("/servers/{$this->server->ulid}/workers/status")
        ->assertOk()->assertExactJson([$worker->ulid => 'running']);

    $this->ssh->failConnections();
    $this->actingAs($this->owner)->getJson("/servers/{$this->server->ulid}/workers/status")
        ->assertOk()->assertExactJson([$worker->ulid => 'unknown']);
    expect(ServerTask::query()->count())->toBe(0);
});

it('hides another team server and blocks viewers from changes', function () {
    $worker = workerOn($this->server);
    $other = Server::factory()->ready()->create();
    $viewer = serverMember($this->server, TeamRole::Viewer);
    $url = "/servers/{$this->server->ulid}/workers";

    $this->actingAs($this->owner)->post("/servers/{$other->ulid}/workers", ['command' => 'x', 'processes' => 1])->assertNotFound();
    $this->actingAs($this->owner)->post("/servers/{$other->ulid}/workers/{$worker->ulid}/restart")->assertNotFound();
    $this->actingAs($this->owner)->getJson("/servers/{$other->ulid}/workers/status")->assertNotFound();
    $this->actingAs($viewer)->post($url, ['command' => 'x', 'processes' => 1])->assertForbidden();
    $this->actingAs($viewer)->put("{$url}/{$worker->ulid}", ['command' => 'x', 'processes' => 1])->assertForbidden();
    $this->actingAs($viewer)->delete("{$url}/{$worker->ulid}")->assertForbidden();
    $this->actingAs($viewer)->post("{$url}/{$worker->ulid}/stop")->assertForbidden();
    $this->actingAs($viewer)->post("{$url}/sync")->assertForbidden();

    expect($this->ssh->scripts)->toBe([]);
    $this->actingAs($viewer)->getJson("{$url}/status")->assertOk();
});

it('updates a worker and re-renders its program', function () {
    $worker = workerOn($this->server, ['command' => 'php old.php']);

    $this->actingAs($this->owner)->put("/servers/{$this->server->ulid}/workers/{$worker->ulid}", ['command' => 'php new.php', 'processes' => 4])
        ->assertSessionHasNoErrors();

    $worker->refresh();
    expect($worker->command)->toBe('php new.php')->and($worker->processes)->toBe(4)
        ->and(workerScripts($this->ssh))->toContain("command=php new.php\n")->toContain('numprocs=4');
});

<?php

declare(strict_types=1);

use App\Domains\Provisioning\TaskOutputStream;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Channels\ServerChannel;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Events\ServerTaskOutput;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;

it('records a finished task and broadcasts its output', function () {
    Event::fake([ServerTaskOutput::class]);
    FakeSshService::install()->respondTo('/hello/', new CommandResult(0, "hello world\n", false));
    $server = Server::factory()->ready()->create();
    $user = User::factory()->create();

    $task = app(TaskRunner::class)->run($server, 'Say hello', "echo hello\n", $user);

    expect($task->status)->toBe(ServerTaskStatus::Finished)
        ->and($task->exit_code)->toBe(0)
        ->and($task->output)->toBe("hello world\n")
        ->and($task->user_id)->toBe($user->id)
        ->and($task->started_at)->not->toBeNull()
        ->and($task->finished_at)->not->toBeNull();
    Event::assertDispatched(ServerTaskOutput::class, fn (ServerTaskOutput $e) => $e->serverUlid === $server->ulid
        && $e->taskUlid === $task->ulid
        && $e->chunk === "hello world\n");
});

it('keeps only the last megabyte of output', function () {
    Event::fake([ServerTaskOutput::class]);
    $huge = str_repeat('a', 1_200_000).'THE-END';
    FakeSshService::install()->respondTo('/big/', new CommandResult(0, $huge, false));

    $task = app(TaskRunner::class)->run(Server::factory()->ready()->create(), 'Big', 'big');

    expect(strlen($task->fresh()->output))->toBe(TaskRunner::MAX_OUTPUT_BYTES)
        ->and($task->fresh()->output)->toEndWith('THE-END');
});

it('marks timeouts and failures', function () {
    FakeSshService::install()
        ->respondTo('/slow/', new CommandResult(-1, 'partial', true))
        ->respondTo('/bad/', new CommandResult(2, 'nope', false));
    $server = Server::factory()->ready()->create();

    expect(app(TaskRunner::class)->run($server, 'Slow', 'slow')->status)->toBe(ServerTaskStatus::TimedOut)
        ->and(app(TaskRunner::class)->run($server, 'Bad', 'bad')->status)->toBe(ServerTaskStatus::Failed);
});

it('records the reason when the server cannot be reached', function () {
    FakeSshService::install()->failConnections();
    $server = Server::factory()->ready()->create();

    expect(fn () => app(TaskRunner::class)->run($server, 'Unreachable', 'x'))->toThrow(SshException::class);
    $task = $server->tasks()->sole();
    expect($task->status)->toBe(ServerTaskStatus::Failed)
        ->and($task->output)->toContain("Couldn't reach");
});

it('authorises the server channel for team members only', function () {
    $alice = User::factory()->withPersonalTeam()->create();
    $bob = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->create(['team_id' => $alice->current_team_id]);

    expect((new ServerChannel)->join($alice, $server->ulid))->toBeTrue()
        ->and((new ServerChannel)->join($bob, $server->ulid))->toBeFalse()
        ->and((new ServerChannel)->join($alice, '01NOTAREALULID000000000000'))->toBeFalse();
});

it('keeps working when live broadcasting is down', function () {
    Broadcast::extend('failing', fn () => new class extends Broadcaster
    {
        public function auth($request) {}

        public function validAuthenticationResponse($request, $result) {}

        public function broadcast(array $channels, $event, array $payload = [])
        {
            throw new BroadcastException('Reverb is down');
        }
    });
    config(['broadcasting.connections.failing' => ['driver' => 'failing'], 'broadcasting.default' => 'failing']);
    FakeSshService::install()->respondTo('/hello/', new CommandResult(0, "hello\n", false));
    $server = Server::factory()->ready()->create();

    $task = app(TaskRunner::class)->run($server, 'Say hello', 'echo hello');
    $server->transitionTo(ServerStatus::Offline);

    expect($task->status)->toBe(ServerTaskStatus::Finished)
        ->and($server->fresh()->status)->toBe(ServerStatus::Offline);
});

it('never splits a multi-byte character between flushes', function () {
    Event::fake([ServerTaskOutput::class]);
    $server = Server::factory()->ready()->create();
    $task = ServerTask::query()->create(['server_id' => $server->id, 'name' => 'x', 'status' => ServerTaskStatus::Running]);
    $stream = new TaskOutputStream($server, $task);

    $stream->write("caf\xC3");   // first byte of "é"
    $stream->flush();
    $stream->write("\xA9 ok\n"); // second byte
    $stream->flush();

    expect($task->fresh()->output)->toBe("café ok\n");
    Event::assertDispatched(ServerTaskOutput::class, fn (ServerTaskOutput $e) => mb_check_encoding($e->chunk, 'UTF-8'));
});

it('stores invalid bytes as replacement characters instead of failing', function () {
    $server = Server::factory()->ready()->create();
    $task = ServerTask::query()->create(['server_id' => $server->id, 'name' => 'x', 'status' => ServerTaskStatus::Running]);
    $stream = new TaskOutputStream($server, $task);

    $stream->write("bad \xFF\xFE byte\n");
    $stream->flush();

    expect(mb_check_encoding($task->fresh()->output, 'UTF-8'))->toBeTrue()
        ->and($task->fresh()->output)->toContain('byte');
});

it('broadcasts large output in pieces of at most 4 KB', function () {
    Event::fake([ServerTaskOutput::class]);
    $server = Server::factory()->ready()->create();
    $task = ServerTask::query()->create(['server_id' => $server->id, 'name' => 'x', 'status' => ServerTaskStatus::Running]);
    $stream = new TaskOutputStream($server, $task);

    $stream->write(str_repeat('é', 10_000)); // 20 KB
    $stream->flush();

    Event::assertDispatchedTimes(ServerTaskOutput::class, 5);
    Event::assertNotDispatched(ServerTaskOutput::class, fn (ServerTaskOutput $e) => strlen($e->chunk) > 4096 || ! mb_check_encoding($e->chunk, 'UTF-8'));
});

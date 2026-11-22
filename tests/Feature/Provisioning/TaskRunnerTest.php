<?php

declare(strict_types=1);

use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Channels\ServerChannel;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Events\ServerTaskOutput;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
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

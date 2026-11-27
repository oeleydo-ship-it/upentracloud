<?php

declare(strict_types=1);

use App\Domains\Provisioning\Steps\RunProvisioningScript;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Services\PhpseclibSshService;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;

it('closes a task left running when its job is interrupted and says so', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Provisioning]);
    $task = ServerTask::query()->create([
        'server_id' => $server->id, 'name' => 'Provision server', 'status' => ServerTaskStatus::Running, 'started_at' => now(),
    ]);

    (new RunProvisioningScript($server->id))->failed(new MaxAttemptsExceededException('attempted too many times'));

    $server = Server::withoutTeamScope()->findOrFail($server->id);
    expect($task->fresh()->status)->toBe(ServerTaskStatus::Failed)
        ->and($task->fresh()->finished_at)->not->toBeNull()
        ->and($task->fresh()->output)->toContain('The setup job was interrupted')
        ->and($server->status)->toBe(ServerStatus::Failed)
        ->and($server->failure_reason)->toBe('The setup job was interrupted before it finished. Retry to continue from this step.');
});

it('runs long server jobs on one supervisor only', function () {
    $defaults = config('horizon.defaults');

    expect($defaults['supervisor-1']['queue'])->not->toContain('provisioning')->not->toContain('ssh')
        ->and($defaults['supervisor-long']['queue'])->toContain('provisioning')->toContain('ssh')
        ->and($defaults['supervisor-long']['connection'])->toBe('redis-long')
        ->and(config('queue.connections.redis-long.retry_after'))->toBeGreaterThan($defaults['supervisor-long']['timeout']);
});

it('releases an orphaned SSH script lock when an interrupted step fails', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Provisioning]);
    $lockKey = PhpseclibSshService::scriptLockKey($server->id);
    expect(Cache::lock($lockKey, 3560)->get())->toBeTrue();

    (new RunProvisioningScript($server->id))->failed(new MaxAttemptsExceededException('attempted too many times'));

    expect(Cache::lock($lockKey, 60)->get())->toBeTrue();
});

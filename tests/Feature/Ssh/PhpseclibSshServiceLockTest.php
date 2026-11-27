<?php

declare(strict_types=1);

use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Services\PhpseclibSshService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

it('converts a script lock timeout into an SshException', function () {
    $server = Server::factory()->make(['id' => 42]);

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')
        ->once()
        ->with(30)
        ->andThrow(new LockTimeoutException('Timed out waiting for lock'));

    Cache::shouldReceive('lock')
        ->once()
        ->with(PhpseclibSshService::scriptLockKey(42), 1860)
        ->andReturn($lock);

    expect(fn () => app(PhpseclibSshService::class)->runScript($server, 'echo hello'))
        ->toThrow(SshException::class, 'Another task is still running on this server. Try again when it finishes.');
});

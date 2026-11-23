<?php

declare(strict_types=1);

namespace App\Domains\Databases\Jobs;

use App\Domains\Databases\Actions\InstallPostgres;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Installing packages takes minutes, so it runs on the long SSH queue. */
final class InstallPostgresJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 960;

    public function __construct(public readonly int $serverId, public readonly ?int $userId = null)
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('ssh');
    }

    public function handle(InstallPostgres $install): void
    {
        $server = Server::withoutTeamScope()->find($this->serverId);

        if ($server !== null) {
            $install->handle($server, $this->userId === null ? null : User::query()->find($this->userId));
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Servers\Jobs;

use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Tools\PhpManager;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** apt-installs one allowlisted PHP extension as a recorded server task (shown on the server page). */
final class InstallPhpExtension implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $serverId, public readonly string $extension, public readonly ?int $userId) {}

    public function handle(TaskRunner $tasks): void
    {
        $server = Server::withoutTeamScope()->find($this->serverId);
        if ($server === null) {
            return;
        }

        try {
            $tasks->run(
                $server,
                "Install PHP extension {$this->extension}",
                PhpManager::installScript($this->extension),
                $this->userId !== null ? User::query()->find($this->userId) : null,
                600,
            );
        } catch (SshException) {
            // TaskRunner already recorded the task as failed.
        }
    }
}

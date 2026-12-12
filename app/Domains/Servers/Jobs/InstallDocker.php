<?php

declare(strict_types=1);

namespace App\Domains\Servers\Jobs;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Installs Docker Engine on a server that lacks it (a server brought in before Docker came with
 * provisioning, or one where it was removed), as a recorded server task. Docker, Go and Rust apps
 * build and run in it.
 */
final class InstallDocker implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public function __construct(public readonly int $serverId, public readonly ?int $userId) {}

    public function handle(TaskRunner $tasks, ScriptRenderer $scripts): void
    {
        $server = Server::withoutTeamScope()->find($this->serverId);
        if ($server === null) {
            return;
        }

        try {
            $task = $tasks->run(
                $server,
                'Install Docker',
                $scripts->render('servers.install-docker'),
                $this->userId !== null ? User::query()->find($this->userId) : null,
                900,
            );

            if ($task->exit_code === 0) {
                $server->forceFill(['docker_installed_at' => now()])->save();
            }
        } catch (SshException) {
            // TaskRunner already recorded the task as failed.
        }
    }
}

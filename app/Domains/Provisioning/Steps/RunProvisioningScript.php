<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;

/** Installs the server stack (resources/scripts/provision.sh.blade.php). */
final class RunProvisioningScript extends ProvisioningStep
{
    public int $timeout = 3600;

    protected function run(Server $server): void
    {
        if ($server->status !== ServerStatus::Provisioning) {
            return;
        }

        $script = app(ScriptRenderer::class)->render('provision', [
            'serverName' => $server->name,
            'publicKey' => (string) $server->sshKey?->public_key,
            'sshPort' => $server->ssh_port,
        ]);

        $task = app(TaskRunner::class)->run($server, 'Provision server', $script, timeout: 3500);

        if ($task->exit_code !== 0) {
            throw new ProvisioningFailed($task->exit_code === null
                ? 'The provisioning script timed out. Check the output, then retry.'
                : "The provisioning script stopped with exit code {$task->exit_code}. Check the output, then retry.");
        }
    }
}

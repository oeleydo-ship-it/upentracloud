<?php

declare(strict_types=1);

namespace App\Domains\Provisioning\Steps;

use App\Domains\Provisioning\Exceptions\ProvisioningFailed;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use Illuminate\Support\Str;

/**
 * Issues a fresh agent token ("{server ulid}.{secret}", only the secret's hash is
 * stored) and installs the metrics agent with it.
 */
final class InstallAgent extends ProvisioningStep
{
    public int $timeout = 600;

    protected function run(Server $server): void
    {
        if ($server->status !== ServerStatus::Provisioning) {
            return;
        }

        $secret = Str::random(40);
        $server->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();

        $script = app(ScriptRenderer::class)->render('install-agent', [
            'agentToken' => "{$server->ulid}.{$secret}",
            'ingestUrl' => url('/api/agent/metrics'),
        ]);

        $task = app(TaskRunner::class)->run($server, 'Install metrics agent', $script, timeout: 300);

        if ($task->exit_code !== 0) {
            throw new ProvisioningFailed("Installing the metrics agent failed (exit code {$task->exit_code}). Check the output, then retry.");
        }
    }
}

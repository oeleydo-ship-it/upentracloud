<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Monitoring\Services\AgentInstaller;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Re-installs the metrics agent, e.g. so servers set up before phase 4 report service status. */
final class UpdateAgent
{
    public function __construct(
        private readonly AgentInstaller $installer,
        private readonly TaskRunner $tasks,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(Server $server, ?User $by = null): void
    {
        if ($server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['server' => 'The server must be ready to update its agent.']);
        }

        $install = $this->installer->prepare($server);

        try {
            $ok = $this->tasks->run($server, 'Update metrics agent', $install['script'], $by, 300)->status === ServerTaskStatus::Finished;
        } catch (SshException $e) {
            report($e);
            $ok = false;
        }

        if (! $ok) {
            throw ValidationException::withMessages(['server' => "Couldn't update the agent. See the activity log for details."]);
        }

        // Only now: until the new script has run, the agent on the server still uses the old token.
        $server->forceFill(['agent_token_hash' => $install['tokenHash']])->save();
        $this->audit->record('server.agent_updated', $server);
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use Illuminate\Support\Str;

/**
 * Issues a fresh agent token ("{server ulid}.{secret}", only the secret's hash is stored)
 * and renders the script that installs the metrics agent with it.
 */
final class AgentInstaller
{
    public function __construct(private readonly ScriptRenderer $scripts) {}

    public function script(Server $server): string
    {
        $secret = Str::random(40);
        $server->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();

        return $this->scripts->render('install-agent', [
            'agentToken' => "{$server->ulid}.{$secret}",
            'ingestUrl' => url('/api/agent/metrics'),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use Illuminate\Support\Str;

/**
 * Renders the script that installs the metrics agent with a fresh token
 * ("{server ulid}.{secret}"). The caller stores the returned hash only once the
 * script has succeeded, so a failed reinstall leaves the running agent working.
 */
final class AgentInstaller
{
    public function __construct(private readonly ScriptRenderer $scripts) {}

    /** @return array{script: string, tokenHash: string} */
    public function prepare(Server $server): array
    {
        $secret = Str::random(40);

        return [
            'script' => $this->scripts->render('install-agent', [
                'agentToken' => "{$server->ulid}.{$secret}",
                'ingestUrl' => url('/api/agent/metrics'),
            ]),
            'tokenHash' => hash('sha256', $secret),
        ];
    }
}

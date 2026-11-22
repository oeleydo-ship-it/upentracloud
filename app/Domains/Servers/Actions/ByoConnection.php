<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use Illuminate\Support\Str;

/**
 * Bring-your-own-server handshake: a single-use, 60-minute token in a
 * `curl … | sudo bash` command. Only the token's hash is stored.
 */
final class ByoConnection
{
    public const TTL_MINUTES = 60;

    public function __construct(private readonly ProvisioningPipeline $pipeline) {}

    /** Issue a new install command (replacing any earlier one) and return it. */
    public function issueCommand(Server $server): string
    {
        $token = Str::random(40);

        $server->forceFill([
            'byo_token_hash' => hash('sha256', $token),
            'byo_token_expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ])->save();

        return 'curl -fsSL '.url("/byo/{$token}.sh").' | sudo bash';
    }

    /** The pending BYO server a still-valid token belongs to. */
    public function findByToken(string $token): ?Server
    {
        return Server::withoutTeamScope()
            ->with('sshKey')
            ->where('mode', ServerMode::Byo)
            ->where('status', ServerStatus::Pending)
            ->where('byo_token_hash', hash('sha256', $token))
            ->where('byo_token_expires_at', '>', now())
            ->first();
    }

    /** The server is reachable (or the user says so): start provisioning at the SSH check. */
    public function connect(Server $server): void
    {
        $server->forceFill(['byo_token_hash' => null, 'byo_token_expires_at' => null])->save();
        $server->transitionTo(ServerStatus::Connecting, 'Connecting to your server');

        $this->pipeline->start($server);
    }
}

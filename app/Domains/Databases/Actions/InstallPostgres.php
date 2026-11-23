<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/** Installs PostgreSQL 16 (Ubuntu 24.04's default) on a server. Safe to run again. */
final class InstallPostgres
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Server $server, ?User $by = null): bool
    {
        if (! $this->script->installPostgres($server, $by)) {
            return false;
        }

        $server->forceFill(['postgres_installed_at' => now()])->save();
        $this->audit->record('server.postgres_installed', $server, team: Team::query()->find($server->team_id));

        return true;
    }
}

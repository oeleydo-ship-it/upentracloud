<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Scheduling\Models\Worker;
use App\Models\User;

final class DeleteWorker
{
    public function __construct(
        private readonly SyncWorkers $sync,
        private readonly AuditLogger $audit,
    ) {}

    /** @return bool whether the server was updated (Supervisor stops removed programs) */
    public function handle(Worker $worker, ?User $by = null): bool
    {
        $server = $worker->server;
        $worker->delete();
        $this->audit->record('worker.deleted', $worker, ['command' => $worker->command]);

        return $this->sync->handle($server, $by);
    }
}

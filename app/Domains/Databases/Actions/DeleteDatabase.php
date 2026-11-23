<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Databases\Services\DatabaseSql;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class DeleteDatabase
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(DatabaseInstance $db, string $confirm, ?User $by = null): void
    {
        if ($confirm !== $db->name) {
            throw ValidationException::withMessages(['confirm' => 'Type the database name to delete it.']);
        }

        $name = $db->name;
        if (! $this->script->run($db->server, $db->engine, "Delete database {$name}", DatabaseSql::dropDatabase($db->engine, $name), $by)) {
            throw ValidationException::withMessages(['confirm' => "Couldn't delete {$name} on the server. See the activity log for details."]);
        }

        $db->delete();
        $this->audit->record('database.deleted', $db, ['name' => $name, 'engine' => $db->engine->value]);
    }
}

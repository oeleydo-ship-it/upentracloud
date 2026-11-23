<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Services\DatabaseScript;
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
        $applied = match ($db->engine) {
            DatabaseEngine::MySql => $this->script->mysql($db->server, "Delete database {$name}", [
                "DROP DATABASE IF EXISTS `{$name}`;",
            ], $by),
            DatabaseEngine::PostgreSql => false,
        };

        if (! $applied) {
            throw ValidationException::withMessages(['confirm' => "Couldn't delete {$name} on the server. See the activity log for details."]);
        }

        $db->delete();
        $this->audit->record('database.deleted', $db, ['name' => $name, 'engine' => $db->engine->value]);
    }
}

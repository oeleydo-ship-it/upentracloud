<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Databases\Services\DatabaseSql;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class DeleteDatabaseUser
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(DatabaseUser $user, string $confirm, ?User $by = null): void
    {
        if ($confirm !== $user->username) {
            throw ValidationException::withMessages(['confirm' => 'Type the username to delete it.']);
        }

        $sql = DatabaseSql::dropUser($user->engine, $user->username, UpdateDatabaseUser::allNames($user->server, $user->engine));

        if (! $this->script->run($user->server, $user->engine, "Delete database user {$user->username}", $sql, $by)) {
            throw ValidationException::withMessages(['confirm' => "Couldn't delete {$user->username} on the server. See the activity log for details."]);
        }

        $user->delete();
        $this->audit->record('database_user.deleted', $user, ['username' => $user->username]);
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\DatabaseNames;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Databases\Services\DatabaseSql;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CreateDatabaseUser
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $databaseUlids
     * @return array{DatabaseUser, string} the user and its one-time plain password
     *
     * @throws ValidationException
     */
    public function handle(Server $server, string $username, DatabaseEngine $engine, array $databaseUlids, ?User $by = null, ?int $applicationId = null): array
    {
        DatabaseNames::validate($username, 'username');
        CreateDatabase::ensureUsable($server, $engine, 'username');
        $granted = UpdateDatabaseUser::resolve($server, $engine, $databaseUlids);
        $password = Str::random(32);

        try {
            $user = DatabaseUser::query()->create([
                'application_id' => $applicationId, 'team_id' => $server->team_id, 'server_id' => $server->id, 'engine' => $engine,
                'username' => $username, 'password' => $password,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => "{$username} already exists on this server."]);
        }

        $names = array_values($granted->map(fn (DatabaseInstance $db) => $db->name)->all());
        $sql = DatabaseSql::createUser($engine, $username, $password, $names, UpdateDatabaseUser::allNames($server, $engine));

        if (! $this->script->run($server, $engine, "Create database user {$username}", $sql, $by)) {
            $user->delete();

            throw ValidationException::withMessages(['username' => "Couldn't create {$username} on the server. It may already exist there; see the activity log for details."]);
        }

        $user->databases()->attach($granted->modelKeys());
        $this->audit->record('database_user.created', $user, ['username' => $username, 'engine' => $engine->value, 'databases' => $names]);

        return [$user, $password];
    }
}

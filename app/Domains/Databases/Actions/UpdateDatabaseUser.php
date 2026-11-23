<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Databases\Services\DatabaseSql;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/** Changes which databases a user can use. The server is updated first; the stored access follows. */
final class UpdateDatabaseUser
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $databaseUlids
     *
     * @throws ValidationException
     */
    public function handle(DatabaseUser $user, array $databaseUlids, ?User $by = null): void
    {
        $server = $user->server;
        $granted = self::resolve($server, $user->engine, $databaseUlids);
        $names = array_values($granted->map(fn (DatabaseInstance $db) => $db->name)->all());
        $sql = DatabaseSql::grants($user->engine, $user->username, $names, self::allNames($server, $user->engine));

        if (! $this->script->run($server, $user->engine, "Change access for {$user->username}", $sql, $by)) {
            throw ValidationException::withMessages(['databases' => "Couldn't change access on the server. See the activity log for details."]);
        }

        $user->databases()->sync($granted->modelKeys());
        $this->audit->record('database_user.access_changed', $user, ['username' => $user->username, 'databases' => $names]);
    }

    /**
     * The chosen databases, which must all be on this server and use this engine.
     *
     * @param  list<string>  $ulids
     * @return Collection<int, DatabaseInstance>
     *
     * @throws ValidationException
     */
    public static function resolve(Server $server, DatabaseEngine $engine, array $ulids): Collection
    {
        $ulids = array_values(array_unique($ulids));
        $databases = DatabaseInstance::withoutTeamScope()
            ->where('server_id', $server->id)->where('engine', $engine)->whereIn('ulid', $ulids)
            ->orderBy('name')->get();

        if ($databases->count() !== count($ulids)) {
            throw ValidationException::withMessages(['databases' => 'Choose databases on this server that use the same engine.']);
        }

        return $databases;
    }

    /** @return list<string> */
    public static function allNames(Server $server, DatabaseEngine $engine): array
    {
        return array_values(DatabaseInstance::withoutTeamScope()
            ->where('server_id', $server->id)->where('engine', $engine)
            ->orderBy('name')->get()
            ->map(fn (DatabaseInstance $db) => $db->name)->all());
    }
}

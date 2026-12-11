<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Services\DatabaseNames;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Databases\Services\DatabaseSql;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateDatabase
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  bool  $enforcePlan  false only for deploy-time auto-provisioning, which must not fail a deploy
     *
     * @throws ValidationException
     */
    public function handle(Server $server, string $name, DatabaseEngine $engine, ?User $by = null, bool $enforcePlan = true, ?int $applicationId = null): DatabaseInstance
    {
        DatabaseNames::validate($name, 'name');
        self::ensureUsable($server, $engine, 'name');

        try {
            $db = DB::transaction(function () use ($server, $engine, $name, $enforcePlan, $applicationId): DatabaseInstance {
                if ($enforcePlan) {
                    app(PlanLimitGuard::class)->ensure(Team::query()->findOrFail($server->team_id), 'databases');
                }

                return DatabaseInstance::query()->create([
                    'application_id' => $applicationId, 'team_id' => $server->team_id, 'server_id' => $server->id, 'engine' => $engine, 'name' => $name,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => "{$name} already exists on this server."]);
        }

        if (! $this->script->run($server, $engine, "Create database {$name}", DatabaseSql::createDatabase($engine, $name), $by)) {
            $db->delete();

            throw ValidationException::withMessages(['name' => "Couldn't create {$name} on the server. It may already exist there; see the activity log for details."]);
        }

        $this->audit->record('database.created', $db, ['name' => $name, 'engine' => $engine->value]);

        return $db;
    }

    /** @throws ValidationException */
    public static function ensureUsable(Server $server, DatabaseEngine $engine, string $field): void
    {
        if ($server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages([$field => 'The server must be ready before you can add databases.']);
        }

        if ($engine === DatabaseEngine::PostgreSql && $server->postgres_installed_at === null) {
            throw ValidationException::withMessages([$field => 'Install PostgreSQL on this server first.']);
        }
    }
}

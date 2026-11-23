<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Services\DatabaseNames;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class CreateDatabase
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException */
    public function handle(Server $server, string $name, DatabaseEngine $engine, ?User $by = null): DatabaseInstance
    {
        DatabaseNames::validate($name, 'name');
        self::ensureUsable($server, $engine, 'name');

        try {
            $db = DatabaseInstance::query()->create([
                'team_id' => $server->team_id, 'server_id' => $server->id, 'engine' => $engine, 'name' => $name,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => "{$name} already exists on this server."]);
        }

        $applied = match ($engine) {
            DatabaseEngine::MySql => $this->script->mysql($server, "Create database {$name}", [
                "CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;",
            ], $by),
            DatabaseEngine::PostgreSql => false,
        };

        if (! $applied) {
            $db->delete();

            throw ValidationException::withMessages(['name' => "Couldn't create {$name} on the server. See the activity log for details."]);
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

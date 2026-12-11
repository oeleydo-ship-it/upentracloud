<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Actions\CreateDatabase;
use App\Domains\Databases\Actions\CreateDatabaseUser;
use App\Domains\Databases\Actions\DeleteDatabase;
use App\Domains\Databases\Actions\UpdateDatabaseUser;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DatabaseController extends Controller
{
    public function store(Request $request, Server $server, CreateDatabase $create): RedirectResponse
    {
        Gate::authorize('create', [DatabaseInstance::class, $server]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'engine' => ['sometimes', Rule::enum(DatabaseEngine::class)],
        ]);

        $db = $create->handle($server, $data['name'], DatabaseEngine::from($data['engine'] ?? 'mysql'), $request->user());

        return $this->done("Database {$db->name} created.");
    }

    public function destroy(Request $request, Server $server, DatabaseInstance $database, DeleteDatabase $delete): RedirectResponse
    {
        Gate::authorize('delete', $database);
        $delete->handle($database, (string) $request->input('confirm', ''), $request->user());

        return $this->done("Database {$database->name} deleted.");
    }

    /**
     * Verifies over SSH that the database engine is running on the server and the target database exists.
     */
    public function testConnection(Server $server, DatabaseInstance $database, SshService $ssh): JsonResponse
    {
        Gate::authorize('view', $server);

        $safeName = preg_replace('/[^a-z0-9_]/', '', $database->name) ?? '';
        if ($safeName === '' || $safeName !== $database->name) {
            return response()->json(['connected' => false, 'message' => 'Invalid database identifier.'], 422);
        }

        // Always use POSIX single-quoting for remote Linux bash execution regardless of host OS.
        $posixSql = match ($database->engine) {
            DatabaseEngine::MySql => "SELECT CONCAT('VER:', VERSION()); SELECT CONCAT('DB:', SCHEMA_NAME) FROM information_schema.schemata WHERE SCHEMA_NAME = '{$safeName}'; SELECT CONCAT('STATS:', COUNT(*), ':', ROUND(IFNULL(SUM(data_length + index_length) / 1048576, 0), 2)) FROM information_schema.tables WHERE table_schema = '{$safeName}';",
            DatabaseEngine::PostgreSql => "SELECT 'VER:' || current_setting('server_version'); SELECT 'DB:' || datname FROM pg_database WHERE datname = '{$safeName}'; SELECT 'STATS:0:' || round(pg_database_size('{$safeName}') / 1048576.0, 2);",
        };
        $quotedSql = "'".str_replace("'", "'\\''", $posixSql)."'";
        $pgTablesSql = "SELECT 'TABLES:' || COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE';";
        $quotedPgTablesSql = "'".str_replace("'", "'\\''", $pgTablesSql)."'";
        $cmd = $database->engine === DatabaseEngine::MySql
            ? "mysql --protocol=socket -u root -Nse {$quotedSql} 2>&1"
            : "sudo -u postgres psql -Atc {$quotedSql} 2>&1 && sudo -u postgres psql -d '{$safeName}' -Atc {$quotedPgTablesSql} 2>/dev/null || true";

        try {
            $result = $ssh->execute($server, $cmd, timeout: 20);
        } catch (SshException $e) {
            return response()->json([
                'connected' => false,
                'message' => "SSH connection to {$server->name} failed: {$e->getMessage()}",
            ], 422);
        }

        if ($result->exitCode !== 0) {
            return response()->json([
                'connected' => false,
                'message' => trim($result->output) !== '' ? trim($result->output) : "{$database->engine->label()} did not respond on {$server->name}.",
            ], 422);
        }

        $version = '';
        $foundDb = false;
        $tables = 0;
        $sizeMb = '0.00';

        foreach (preg_split('/\r?\n/', trim($result->output)) ?: [] as $line) {
            if (str_starts_with($line, 'VER:')) {
                $version = substr($line, 4);
            } elseif ($line === "DB:{$safeName}") {
                $foundDb = true;
            } elseif (str_starts_with($line, 'STATS:')) {
                $parts = explode(':', substr($line, 6));
                $tables = (int) $parts[0];
                $sizeMb = $parts[1] ?? '0.00';
            } elseif (str_starts_with($line, 'TABLES:')) {
                $tables = (int) substr($line, 7);
            }
        }

        if (! $foundDb) {
            return response()->json([
                'connected' => false,
                'message' => "Database {$database->name} was not found in {$database->engine->label()} on {$server->name}.",
            ], 422);
        }

        return response()->json([
            'connected' => true,
            'engineVersion' => $version !== '' ? $version : $database->engine->label(),
            'tables' => $tables,
            'sizeMb' => $sizeMb,
            'message' => "Connected to {$database->name} on {$server->name} ({$database->engine->label()} {$version}).",
        ]);
    }

    /**
     * Grants/creates a database user and injects DB_* + DATABASE_URL into an application on the same server.
     */
    public function connectApp(
        Request $request,
        Server $server,
        DatabaseInstance $database,
        CreateDatabaseUser $createUser,
        UpdateDatabaseUser $updateUser,
        AuditLogger $audit,
    ): RedirectResponse {
        Gate::authorize('update', $database);

        $data = $request->validate([
            'application_ulid' => ['required', 'string'],
            'database_user_ulid' => ['nullable', 'string'],
            'new_username' => ['nullable', 'string', 'max:32'],
        ]);

        $app = Application::query()
            ->where('server_id', $server->id)
            ->where('ulid', $data['application_ulid'])
            ->firstOrFail();

        Gate::authorize('update', $app);

        $userUlid = trim((string) ($data['database_user_ulid'] ?? ''));

        if ($userUlid !== '') {
            $dbUser = DatabaseUser::query()
                ->where('server_id', $server->id)
                ->where('engine', $database->engine)
                ->where('ulid', $userUlid)
                ->with('databases')
                ->firstOrFail();

            $existingUlids = $dbUser->databases->pluck('ulid')->values()->all();
            if (! in_array($database->ulid, $existingUlids, true)) {
                $updateUser->handle($dbUser, [...$existingUlids, $database->ulid], $request->user());
            }
            $plainPassword = $dbUser->password;
        } else {
            $candidate = trim((string) ($data['new_username'] ?? ''));
            if ($candidate === '') {
                $base = preg_replace('/[^a-z0-9_]/', '_', strtolower($database->name.'_'.$app->slug)) ?? 'app_user';
                $base = ltrim($base, '0123456789_');
                $candidate = substr($base !== '' ? $base : 'app_user', 0, 24);
                if (DatabaseUser::query()->where('server_id', $server->id)->where('engine', $database->engine)->where('username', $candidate)->exists()) {
                    $candidate = substr($candidate, 0, 19).'_'.random_int(100, 999);
                }
            }

            [$dbUser, $plainPassword] = $createUser->handle(
                $server,
                $candidate,
                $database->engine,
                [$database->ulid],
                $request->user(),
            );
            Inertia::flash('databasePassword', ['username' => $dbUser->username, 'password' => $plainPassword]);
        }

        $isDocker = $app->effectiveType() === AppType::Docker;
        $host = $isDocker ? 'host.docker.internal' : '127.0.0.1';
        $port = $database->engine->port();
        $connection = $database->engine === DatabaseEngine::MySql ? 'mysql' : 'pgsql';
        $scheme = $database->engine === DatabaseEngine::MySql ? 'mysql' : 'postgresql';
        $databaseUrl = sprintf(
            '%s://%s:%s@%s:%d/%s',
            $scheme,
            $dbUser->username,
            rawurlencode($plainPassword),
            $host,
            $port,
            $database->name,
        );

        $env = $app->production();
        $injected = [
            'DB_CONNECTION' => $connection,
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_DATABASE' => $database->name,
            'DB_USERNAME' => $dbUser->username,
            'DB_PASSWORD' => $plainPassword,
            'DATABASE_URL' => $databaseUrl,
        ];

        foreach ($injected as $key => $value) {
            $env->variables()->updateOrCreate(['key' => $key], ['value' => $value]);
        }

        $audit->record('database.connected_to_app', $database, [
            'application' => $app->name,
            'username' => $dbUser->username,
        ]);

        return $this->done("Connected {$database->name} ({$dbUser->username}) to {$app->name}. Deploy {$app->name} to apply the updated environment.");
    }

    /**
     * Removes injected DB_* and DATABASE_URL variables from an application's production environment.
     */
    public function disconnectApp(
        Request $request,
        Server $server,
        DatabaseInstance $database,
        AuditLogger $audit,
    ): RedirectResponse {
        Gate::authorize('update', $database);

        $data = $request->validate([
            'application_ulid' => ['required', 'string'],
        ]);

        $app = Application::query()
            ->where('server_id', $server->id)
            ->where('ulid', $data['application_ulid'])
            ->firstOrFail();

        Gate::authorize('update', $app);

        $app->production()
            ->variables()
            ->whereIn('key', [
                'DB_CONNECTION',
                'DB_HOST',
                'DB_PORT',
                'DB_DATABASE',
                'DB_USERNAME',
                'DB_PASSWORD',
                'DATABASE_URL',
            ])
            ->delete();

        $audit->record('database.disconnected_from_app', $database, [
            'application' => $app->name,
        ]);

        return $this->done("Disconnected {$database->name} from {$app->name}. Deploy {$app->name} to apply the updated environment.");
    }

    /**
     * Triggers an on-server compressed SQL dump under /var/backups/upentra/databases.
     */
    public function backup(Server $server, DatabaseInstance $database, SshService $ssh, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('update', $database);

        $safeName = preg_replace('/[^a-z0-9_]/', '', $database->name) ?? '';
        if ($safeName === '' || $safeName !== $database->name) {
            return response()->json(['ok' => false, 'message' => 'Invalid database identifier.'], 422);
        }

        $dumpCmd = $database->engine === DatabaseEngine::MySql
            ? "mysqldump --protocol=socket -u root --single-transaction --quick {$safeName}"
            : "sudo -u postgres pg_dump {$safeName}";

        $cmd = "install -d -m 700 /var/backups/upentra/databases && FILE=\"/var/backups/upentra/databases/{$safeName}_$(date +%Y%m%d_%H%M%S).sql.gz\" && (umask 077; {$dumpCmd} | gzip > \"\$FILE\") && chmod 600 \"\$FILE\" && echo \"BACKUP:\$FILE:\$(stat -c%s \"\$FILE\" 2>/dev/null || echo 0)\"";

        try {
            $result = $ssh->execute($server, $cmd, timeout: 60);
        } catch (SshException $e) {
            return response()->json([
                'ok' => false,
                'message' => "SSH connection to {$server->name} failed: {$e->getMessage()}",
            ], 422);
        }

        if ($result->exitCode !== 0) {
            return response()->json([
                'ok' => false,
                'message' => trim($result->output) !== '' ? trim($result->output) : "Backup failed for {$database->name}.",
            ], 422);
        }

        $path = '';
        $bytes = 0;

        foreach (preg_split('/\r?\n/', trim($result->output)) ?: [] as $line) {
            if (str_starts_with($line, 'BACKUP:')) {
                $parts = explode(':', substr($line, 7), 2);
                $path = $parts[0];
                $bytes = (int) ($parts[1] ?? 0);
            }
        }

        if ($path === '') {
            return response()->json([
                'ok' => false,
                'message' => "Backup completed without reporting a file path for {$database->name}.",
            ], 422);
        }

        $audit->record('database.backed_up', $database, [
            'path' => $path,
            'bytes' => $bytes,
        ]);

        return response()->json([
            'ok' => true,
            'path' => $path,
            'bytes' => $bytes,
            'message' => "Backup saved to {$path}.",
        ]);
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}

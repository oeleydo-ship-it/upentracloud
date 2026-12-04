<?php

declare(strict_types=1);

namespace App\Domains\Servers\Presenters;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use Illuminate\Support\Collection;

/**
 * Props for the server page's Databases, Cron and Workers tabs. Database passwords are
 * never included: they are shown once, by flash, to whoever created or rotated them.
 */
final class OperatePresenter
{
    /** @return list<array<string, mixed>> */
    public function databases(Server $server): array
    {
        $databases = DatabaseInstance::query()
            ->where('server_id', $server->id)
            ->with('users')
            ->orderBy('engine')
            ->orderBy('name')
            ->get();

        $connected = self::connectedAppsByDatabase($databases);

        return array_values($databases
            ->map(fn (DatabaseInstance $db) => self::database($db, $connected[$db->id] ?? []))
            ->all());
    }

    /**
     * @param  list<array{ulid: string, name: string, typeLabel: string}>  $connectedApps
     * @return array<string, mixed>
     */
    public static function database(DatabaseInstance $db, array $connectedApps = []): array
    {
        return [
            'ulid' => $db->ulid,
            'name' => $db->name,
            'engine' => $db->engine->value,
            'engineLabel' => $db->engine->label(),
            'host' => '127.0.0.1',
            'port' => $db->engine->port(),
            'users' => array_values($db->users->sortBy('username')->map(fn (DatabaseUser $u) => $u->username)->all()),
            'connectedApps' => $connectedApps,
        ];
    }

    /**
     * Matches apps on the same server whose production DB_DATABASE or DATABASE_URL points to each database.
     *
     * @param  Collection<int, DatabaseInstance>  $databases
     * @return array<int, list<array{ulid: string, name: string, typeLabel: string, url: string|null, domain: string|null}>>
     */
    public static function connectedAppsByDatabase(Collection $databases): array
    {
        $serverIds = $databases->pluck('server_id')->unique()->values()->all();
        if ($serverIds === []) {
            return [];
        }

        $appsByServer = Application::query()
            ->whereIn('server_id', $serverIds)
            ->with([
                'domains',
                'environments' => fn ($q) => $q
                    ->where('name', 'production')
                    ->with(['variables' => fn ($vq) => $vq->whereIn('key', ['DB_DATABASE', 'DATABASE_URL', 'DB_CONNECTION'])]),
            ])
            ->orderBy('name')
            ->get()
            ->groupBy('server_id');

        $result = [];

        foreach ($databases as $db) {
            $serverApps = $appsByServer->get($db->server_id) ?? collect();
            $matched = [];

            foreach ($serverApps as $app) {
                $prod = $app->environments->first();
                if (! $prod) {
                    continue;
                }

                $vars = $prod->variables->mapWithKeys(fn ($v) => [$v->key => (string) $v->value])->all();
                if (self::appMatchesDatabase($vars, $db)) {
                    $primaryDomain = $app->domains->sortByDesc('is_primary')->first();
                    $scheme = ($primaryDomain->ssl_status->value ?? null) === 'active' ? 'https' : 'http';
                    $matched[] = [
                        'ulid' => $app->ulid,
                        'name' => $app->name,
                        'typeLabel' => ($app->detected_type ?? $app->type)->label(),
                        'url' => $primaryDomain !== null ? "{$scheme}://{$primaryDomain->hostname}" : null,
                        'domain' => $primaryDomain?->hostname,
                    ];
                }
            }

            $result[$db->id] = $matched;
        }

        return $result;
    }

    /** @param array<string, string> $vars */
    private static function appMatchesDatabase(array $vars, DatabaseInstance $db): bool
    {
        $dbName = trim($vars['DB_DATABASE'] ?? '');
        if ($dbName !== '' && $dbName === $db->name) {
            $conn = strtolower(trim($vars['DB_CONNECTION'] ?? ''));
            if ($conn === '' || self::schemeMatchesEngine($conn, $db->engine)) {
                return true;
            }
        }

        $url = trim($vars['DATABASE_URL'] ?? '');
        if ($url !== '') {
            $parsed = parse_url($url);
            $scheme = is_array($parsed) ? strtolower((string) ($parsed['scheme'] ?? '')) : '';
            $pathDb = is_array($parsed) ? ltrim((string) ($parsed['path'] ?? ''), '/') : '';

            if ($pathDb === '' && preg_match('/^([a-z0-9+.-]+):\/\/[^\/]+\/([^?]+)/i', $url, $m) === 1) {
                $scheme = strtolower($m[1]);
                $pathDb = $m[2];
            }

            if ($pathDb === $db->name && ($scheme === '' || self::schemeMatchesEngine($scheme, $db->engine))) {
                return true;
            }
        }

        return false;
    }

    private static function schemeMatchesEngine(string $scheme, DatabaseEngine $engine): bool
    {
        return match ($engine) {
            DatabaseEngine::MySql => in_array($scheme, ['mysql', 'mysql2', 'mariadb'], true),
            DatabaseEngine::PostgreSql => in_array($scheme, ['pgsql', 'postgres', 'postgresql'], true),
        };
    }

    /** @return list<array<string, mixed>> */
    public function databaseUsers(Server $server): array
    {
        return array_values(DatabaseUser::query()->where('server_id', $server->id)->with('databases')->orderBy('engine')->orderBy('username')->get()
            ->map(fn (DatabaseUser $u) => [
                'ulid' => $u->ulid,
                'username' => $u->username,
                'engine' => $u->engine->value,
                'databases' => array_values($u->databases->sortBy('name')->map(fn (DatabaseInstance $db) => $db->ulid)->all()),
            ])->all());
    }

    /** @return list<array<string, mixed>> */
    public function cronJobs(Server $server): array
    {
        return array_values(CronJob::query()->where('server_id', $server->id)->with('application')->orderBy('id')->get()
            ->map(fn (CronJob $job) => [
                'ulid' => $job->ulid,
                'expression' => $job->expression,
                'command' => $job->command,
                'description' => $job->description,
                'appName' => $job->application?->name,
                'applicationUlid' => $job->application?->ulid,
            ])->all());
    }

    /** @return list<array<string, mixed>> */
    public function workers(Server $server): array
    {
        return array_values(Worker::query()->where('server_id', $server->id)->with('application')->orderBy('id')->get()
            ->map(fn (Worker $worker) => [
                'ulid' => $worker->ulid,
                'command' => $worker->command,
                'directory' => $worker->directory,
                'processes' => $worker->processes,
                'appName' => $worker->application?->name,
                'applicationUlid' => $worker->application?->ulid,
            ])->all());
    }

    /** @return list<array{ulid: string, name: string, hasScheduler: bool}> */
    public function laravelApps(Server $server): array
    {
        $scheduled = CronJob::query()->where('server_id', $server->id)->whereNotNull('application_id')->pluck('application_id')->all();

        return array_values(Application::query()->where('server_id', $server->id)->where('type', AppType::Laravel)->orderBy('name')->get()
            ->map(fn (Application $a) => ['ulid' => $a->ulid, 'name' => $a->name, 'hasScheduler' => in_array($a->id, $scheduled, true)])->all());
    }

    /**
     * Apps on the server with a ready-to-run cron command for each, so the New cron job form
     * can fill itself in. The commands are harmless as filled in (they list commands or
     * scripts); the user replaces the last part with the job they want.
     *
     * @return list<array{ulid: string, name: string, command: string, description: string}>
     */
    public function cronApps(Server $server): array
    {
        return array_values(Application::query()->where('server_id', $server->id)->orderBy('name')->get()
            ->map(fn (Application $a) => self::cronApp($a))->all());
    }

    /** @return array{ulid: string, name: string, command: string, description: string} */
    public static function cronApp(Application $app): array
    {
        $current = Shell::quote($app->path().'/current');
        $type = $app->detected_type ?? $app->type;

        [$command, $description] = match (true) {
            $type === AppType::Laravel => ["cd {$current} && php artisan list >> /dev/null 2>&1", "Artisan command for {$app->name}"],
            $type->usesNode() => ["cd {$current} && npm run >> /dev/null 2>&1", "npm script for {$app->name}"],
            default => ['cd '.Shell::quote($app->path()).' && ls >> /dev/null 2>&1', "Task for {$app->name}"],
        };

        return ['ulid' => $app->ulid, 'name' => $app->name, 'command' => $command, 'description' => $description];
    }

    /** @return array<string, mixed> */
    public function serverState(Server $server): array
    {
        $services = $server->service_status ?? [];
        ksort($services);

        return [
            'serviceStatus' => $services === [] ? null : $services,
            'hasAgent' => $server->agent_token_hash !== null,
            'unreachableSince' => $server->unreachable_since?->toIso8601String(),
            'postgresInstalled' => $server->postgres_installed_at !== null,
            'crontabOutOfSync' => $server->crontab_out_of_sync_at !== null,
            'workersOutOfSync' => $server->workers_out_of_sync_at !== null,
        ];
    }
}

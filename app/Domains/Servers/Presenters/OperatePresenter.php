<?php

declare(strict_types=1);

namespace App\Domains\Servers\Presenters;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Models\Server;

/**
 * Props for the server page's Databases, Cron and Workers tabs. Database passwords are
 * never included: they are shown once, by flash, to whoever created or rotated them.
 */
final class OperatePresenter
{
    /** @return list<array<string, mixed>> */
    public function databases(Server $server): array
    {
        return array_values(DatabaseInstance::query()->where('server_id', $server->id)->with('users')->orderBy('engine')->orderBy('name')->get()
            ->map(fn (DatabaseInstance $db) => self::database($db))->all());
    }

    /** @return array<string, mixed> */
    public static function database(DatabaseInstance $db): array
    {
        return [
            'ulid' => $db->ulid,
            'name' => $db->name,
            'engine' => $db->engine->value,
            'engineLabel' => $db->engine->label(),
            'host' => '127.0.0.1',
            'port' => $db->engine->port(),
            'users' => array_values($db->users->sortBy('username')->map(fn (DatabaseUser $u) => $u->username)->all()),
        ];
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

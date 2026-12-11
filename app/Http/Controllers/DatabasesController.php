<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\OperatePresenter;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Every database the team has, across its servers, with connection & app-linking controls. */
class DatabasesController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', Server::class);

        $dbModels = DatabaseInstance::query()->with(['users', 'server'])->orderBy('name')->get();
        $connectedApps = OperatePresenter::connectedAppsByDatabase($dbModels);

        $allServers = Server::query()->orderBy('name')->get();
        $dockerDatabases = OperatePresenter::dockerDatabasesForServers($allServers, $dbModels);

        $databases = [
            ...$dbModels
                ->map(fn (DatabaseInstance $db) => [
                    ...OperatePresenter::database($db, $connectedApps[$db->id] ?? []),
                    'serverUlid' => $db->server->ulid,
                    'serverName' => $db->server->name,
                    'serverIpv4' => $db->server->ipv4,
                    'serverSshPort' => $db->server->ssh_port,
                    'canManage' => Gate::allows('update', $db),
                ])->values()->all(),
            ...$dockerDatabases,
        ];

        $readyServers = Server::query()
            ->where('status', ServerStatus::Ready)
            ->orderBy('name')
            ->get()
            ->filter(fn (Server $s) => Gate::allows('create', [DatabaseInstance::class, $s]))
            ->values();

        $serverIds = $readyServers->pluck('id')->all();

        $usersByServer = $serverIds !== []
            ? DatabaseUser::query()
                ->whereIn('server_id', $serverIds)
                ->with('databases')
                ->orderBy('username')
                ->get()
                ->groupBy('server_id')
            : collect();

        $appsByServer = $serverIds !== []
            ? Application::query()
                ->whereIn('server_id', $serverIds)
                ->where('source', '!=', 'template')
                ->orderBy('name')
                ->get()
                ->groupBy('server_id')
            : collect();

        $servers = $readyServers
            ->map(fn (Server $s) => [
                'ulid' => $s->ulid,
                'name' => $s->name,
                'ipv4' => $s->ipv4,
                'sshPort' => $s->ssh_port,
                'postgresInstalled' => $s->postgres_installed_at !== null,
                'users' => ($usersByServer->get($s->id) ?? collect())
                    ->map(fn (DatabaseUser $u) => [
                        'ulid' => $u->ulid,
                        'username' => $u->username,
                        'engine' => $u->engine->value,
                        'databases' => $u->databases->pluck('ulid')->values()->all(),
                    ])->values()->all(),
                'apps' => ($appsByServer->get($s->id) ?? collect())
                    ->map(fn (Application $a) => [
                        'ulid' => $a->ulid,
                        'name' => $a->name,
                        'typeLabel' => ($a->detected_type ?? $a->type)->label(),
                    ])->values()->all(),
            ])
            ->values()
            ->all();

        return Inertia::render('databases/index', [
            'databases' => $databases,
            'servers' => $servers,
        ]);
    }
}

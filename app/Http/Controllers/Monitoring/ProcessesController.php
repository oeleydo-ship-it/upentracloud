<?php

declare(strict_types=1);

namespace App\Http\Controllers\Monitoring;

use App\Domains\Scheduling\Models\Worker;
use App\Domains\Scheduling\Services\ProcessInspector;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Every worker of the team (queue, Horizon, Reverb, custom) and what runs on each server. */
class ProcessesController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Server::class);

        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();
        $servers = Server::query()->orderBy('name')->get();
        $byId = $servers->keyBy('id');

        return Inertia::render('processes/index', [
            'servers' => $servers->map(fn (Server $s) => [
                'ulid' => $s->ulid, 'name' => $s->name, 'ready' => $s->status === ServerStatus::Ready,
            ])->values()->all(),
            'workers' => Worker::query()->with('application')->orderBy('server_id')->orderBy('id')->get()
                ->map(fn (Worker $w) => [
                    'ulid' => $w->ulid,
                    'id' => $w->id,
                    'kind' => ProcessInspector::kind($w),
                    'command' => $w->command,
                    'directory' => $w->directory,
                    'processes' => $w->processes,
                    'app' => $w->application !== null ? ['ulid' => $w->application->ulid, 'name' => $w->application->name] : null,
                    'serverUlid' => $byId->get($w->server_id)?->ulid,
                ])->values()->all(),
            'canManage' => $team !== null && ($user->hasPermission($team, Permission::ManageServers) || $user->hasPermission($team, Permission::OperateServers)),
        ]);
    }

    /** Live state of the server's workers (per process) and its busiest processes. */
    public function show(Server $server, ProcessInspector $inspector): JsonResponse
    {
        Gate::authorize('view', $server);

        if ($server->status !== ServerStatus::Ready) {
            return response()->json(['error' => "{$server->name} is not ready."], 422);
        }

        try {
            return response()->json([
                'workers' => (object) $inspector->workers($server),
                'top' => $inspector->top($server),
            ]);
        } catch (SshException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}

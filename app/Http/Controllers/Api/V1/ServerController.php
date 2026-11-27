<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Servers\Actions\ServerPower;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\ServerPresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ServerController extends Controller
{
    public function index(Request $request, ServerPresenter $presenter): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('viewAny', Server::class);

        $servers = Server::query()
            ->latest('id')
            ->paginate(25)
            ->through(fn (Server $server) => $presenter->summary($server));

        return response()->json([
            'data' => $servers->items(),
            'meta' => [
                'currentPage' => $servers->currentPage(),
                'lastPage' => $servers->lastPage(),
                'total' => $servers->total(),
            ],
        ]);
    }

    public function show(Request $request, Server $server, ServerPresenter $presenter): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('view', $server);

        return response()->json(['data' => $presenter->detail($server)]);
    }

    public function reboot(Request $request, Server $server, ServerPower $power): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('write') ?? false, 403, 'Token lacks write ability.');
        Gate::authorize('manage', $server);

        $power->reboot($server);

        return response()->json([
            'message' => "{$server->name} is rebooting.",
            'data' => ['ulid' => $server->ulid, 'status' => $server->status->value],
        ], 202);
    }
}

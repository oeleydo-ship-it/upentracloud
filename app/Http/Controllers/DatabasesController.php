<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\OperatePresenter;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Every database the team has, across its servers. Managed on each server's Databases tab. */
class DatabasesController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', Server::class);

        $databases = DatabaseInstance::query()->with(['users', 'server'])->orderBy('name')->get()
            ->map(fn (DatabaseInstance $db) => [
                ...OperatePresenter::database($db),
                'serverUlid' => $db->server->ulid,
                'serverName' => $db->server->name,
            ])->values()->all();

        return Inertia::render('databases/index', ['databases' => $databases]);
    }
}

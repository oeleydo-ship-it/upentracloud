<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Servers\Models\Server;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** The sidebar's Docker item: the team's servers with Docker Engine, each opening its Docker tab. */
final class DockerController extends Controller
{
    public function index(): Response|RedirectResponse
    {
        Gate::authorize('viewAny', Server::class);

        $servers = Server::query()->whereNotNull('docker_installed_at')->orderBy('name')->get()
            ->filter(fn (Server $server) => Gate::allows('view', $server))
            ->values();

        if ($servers->count() === 1) {
            return redirect(self::dockerUrl($servers->first()));
        }

        return Inertia::render('docker/index', [
            'servers' => $servers->map(fn (Server $server) => [
                'ulid' => $server->ulid,
                'name' => $server->name,
                'ipv4' => $server->ipv4,
                'status' => $server->status->value,
                'url' => self::dockerUrl($server),
            ])->all(),
        ]);
    }

    private static function dockerUrl(Server $server): string
    {
        return "/servers/{$server->ulid}/tools?tab=docker";
    }
}

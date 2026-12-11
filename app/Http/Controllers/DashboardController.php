<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Dashboard\Services\DashboardOverview;
use App\Domains\Dashboard\Services\FleetUtilization;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Actions\MoveServersToTeam;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardOverview $overview): Response
    {
        /** @var User $user */
        $user = $request->user();
        $currentTeam = app(CurrentTeam::class)->get();
        $restrictedAppIds = ($currentTeam !== null && $user->isRestrictedToAssignedSites($currentTeam))
            ? $user->assignedApplicationIds($currentTeam)
            : null;

        $allServers = $overview->servers();

        $deploymentsQuery = Deployment::query()
            ->with('application')
            ->latest('id')
            ->limit(8);
        if ($restrictedAppIds !== null) {
            $deploymentsQuery->whereIn('application_id', $restrictedAppIds);
        }

        $recentDeployments = $deploymentsQuery
            ->get()
            ->map(fn (Deployment $deployment) => [
                'ulid' => $deployment->ulid,
                'status' => $deployment->status->value,
                'statusLabel' => $deployment->status->label(),
                'branch' => $deployment->branch,
                'commitSha' => $deployment->commit_sha !== null ? substr($deployment->commit_sha, 0, 7) : null,
                'commitMessage' => $deployment->commit_message,
                'trigger' => $deployment->trigger,
                'createdAt' => $deployment->created_at?->toIso8601String(),
                'application' => [
                    'ulid' => $deployment->application->ulid,
                    'name' => $deployment->application->name,
                ],
            ])
            ->values()
            ->all();

        $teamsQuery = $user->teams()->orderBy('teams.name');
        if ($currentTeam !== null) {
            $teamsQuery->whereKeyNot($currentTeam->id);
        }

        $targetTeams = $teamsQuery
            ->get()
            ->filter(fn (Team $t) => $t->owner_id === $user->id)
            ->map(fn (Team $t) => ['ulid' => $t->ulid, 'name' => $t->name])
            ->values()
            ->all();

        return Inertia::render('dashboard', [
            'stats' => [
                'servers' => $allServers->count(),
                'serversReady' => $allServers->where('status', ServerStatus::Ready)->count(),
                'serversOffline' => $allServers->where('status', ServerStatus::Offline)->count(),
                'applications' => $overview->apps()->count(),
                'databases' => DatabaseInstance::query()->count(),
                'domains' => Domain::query()->count(),
            ],
            'summary' => $overview->summary(),
            'health' => $overview->health(),
            'resources' => $overview->resources(),
            'activity' => $overview->activity($currentTeam),
            'utilizationRanges' => FleetUtilization::RANGES,
            'servers' => $allServers->map(fn (Server $server) => [
                'ulid' => $server->ulid,
                'name' => $server->name,
                'ipv4' => $server->ipv4,
                'region' => $server->region,
            ])->values()->all(),
            'recentDeployments' => $recentDeployments,
            'targetTeams' => $targetTeams,
            'isDefaultProject' => $currentTeam !== null && $currentTeam->personal_team,
        ]);
    }

    /** Team-wide CPU, memory, disk and network from stored agent metrics. */
    public function utilization(Request $request, FleetUtilization $fleet): JsonResponse
    {
        $range = (string) $request->validate(['range' => ['required', Rule::in(FleetUtilization::RANGES)]])['range'];

        return response()->json($fleet->for($range));
    }

    public function moveResources(Request $request, MoveServersToTeam $move): RedirectResponse
    {
        $data = $request->validate([
            'server_ulids' => ['required', 'array', 'min:1'],
            'server_ulids.*' => ['string'],
            'target_team_ulid' => ['required', 'string'],
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var Team|null $sourceTeam */
        $sourceTeam = app(CurrentTeam::class)->get();
        if ($sourceTeam === null || $sourceTeam->owner_id !== $user->id) {
            abort(403, 'Only the project owner can move resources.');
        }

        $targetTeam = Team::query()->where('ulid', $data['target_team_ulid'])->firstOrFail();
        if ($targetTeam->owner_id !== $user->id || $targetTeam->is($sourceTeam)) {
            throw ValidationException::withMessages(['target_team_ulid' => 'Choose another project that you own.']);
        }

        $servers = Server::query()->whereIn('ulid', $data['server_ulids'])->get();
        if ($servers->isEmpty()) {
            throw ValidationException::withMessages(['server_ulids' => 'Select at least one server to move.']);
        }

        $move->handle($servers, $sourceTeam, $targetTeam);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Moved {$servers->count()} server(s) to {$targetTeam->name}."]);

        return back();
    }
}

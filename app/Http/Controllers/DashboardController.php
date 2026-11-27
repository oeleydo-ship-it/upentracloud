<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Servers\Presenters\ServerPresenter;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ServerPresenter $servers, ApplicationPresenter $apps): Response
    {
        $allServers = Server::query()->latest('id')->get();
        $allApps = Application::query()->with(['server', 'domains'])->latest('id')->get();

        $readyCount = $allServers->where('status', ServerStatus::Ready)->count();
        $offlineCount = $allServers->where('status', ServerStatus::Offline)->count();

        $recentDeployments = Deployment::query()
            ->with('application')
            ->latest('id')
            ->limit(8)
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

        /** @var User $user */
        $user = $request->user();
        $currentTeam = app(CurrentTeam::class)->get();

        $teamAudit = $currentTeam !== null
            ? AuditLog::query()
                ->where('team_id', $currentTeam->id)
                ->with('user')
                ->latest('id')
                ->limit(10)
                ->get()
                ->map(fn (AuditLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'actor' => $log->user !== null ? $log->user->name : 'System',
                    'createdAt' => $log->created_at->toIso8601String(),
                ])
                ->values()
                ->all()
            : [];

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
                'serversReady' => $readyCount,
                'serversOffline' => $offlineCount,
                'applications' => $allApps->count(),
                'databases' => DatabaseInstance::query()->count(),
                'domains' => Domain::query()->count(),
            ],
            'servers' => $allServers->take(10)->map(fn (Server $server) => $servers->summary($server))->values()->all(),
            'applications' => $allApps->take(10)->map(fn (Application $a) => $apps->summary($a))->values()->all(),
            'recentDeployments' => $recentDeployments,
            'teamAudit' => $teamAudit,
            'targetTeams' => $targetTeams,
            'isDefaultProject' => $currentTeam !== null && $currentTeam->personal_team,
        ]);
    }

    public function moveResources(Request $request, AuditLogger $audit): RedirectResponse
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

        DB::transaction(function () use ($servers, $targetTeam, $sourceTeam, $audit): void {
            foreach ($servers as $server) {
                Gate::authorize('manage', $server);
                $appIds = Application::withoutTeamScope()->where('server_id', $server->id)->pluck('id')->all();

                if ($appIds !== []) {
                    Domain::withoutTeamScope()->whereIn('application_id', $appIds)->update(['team_id' => $targetTeam->id]);
                    Deployment::withoutTeamScope()->whereIn('application_id', $appIds)->update(['team_id' => $targetTeam->id]);
                    Application::withoutTeamScope()->whereIn('id', $appIds)->update(['team_id' => $targetTeam->id]);
                }

                DatabaseInstance::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);
                DatabaseUser::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);
                CronJob::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);
                Worker::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);
                BackupSchedule::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);
                Backup::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);
                ServerSnapshot::withoutTeamScope()->where('server_id', $server->id)->update(['team_id' => $targetTeam->id]);

                $server->forceFill(['team_id' => $targetTeam->id])->saveQuietly();
                $audit->record('server.moved_to_team', $server, ['to_team' => $targetTeam->name], $sourceTeam);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => "Moved {$servers->count()} server(s) to {$targetTeam->name}."]);

        return back();
    }
}

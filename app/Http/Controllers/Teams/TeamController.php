<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\TerminalSession;
use App\Domains\Servers\Terminal\TerminalMailbox;
use App\Domains\Teams\Actions\CreateTeam;
use App\Domains\Teams\Actions\DeleteTeam;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\StoreTeamRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('teams/create');
    }

    public function store(StoreTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $team = $createTeam->handle($user, $request->string('name')->trim()->toString());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Team {$team->name} created."]);

        return to_route('dashboard');
    }

    public function show(Request $request, Team $team, PlanLimitGuard $limits): Response
    {
        Gate::authorize('view', $team);

        /** @var User $user */
        $user = $request->user();

        $teamAppsCollection = Application::withoutTeamScope()
            ->where('team_id', $team->id)
            ->with('server:id,name')
            ->orderBy('name')
            ->get();

        $appUlidById = $teamAppsCollection->pluck('ulid', 'id')->all();

        $assignmentsByUser = DB::table('team_member_applications')
            ->where('team_id', $team->id)
            ->get()
            ->groupBy('user_id');

        $members = $team->members()->orderBy('team_members.id')->get()->map(function (User $member) use ($user, $team, $assignmentsByUser, $appUlidById): array {
            $assignedIds = ($assignmentsByUser->get($member->id) ?? collect())->pluck('application_id')->all();
            $assignedUlids = array_values(array_filter(array_map(
                static fn ($id): ?string => $appUlidById[(int) $id] ?? null,
                $assignedIds,
            )));
            $customPerms = $member->membership->getAttribute('permissions');

            return [
                'ulid' => $member->ulid,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->membership->getAttribute('role')?->value,
                'isYou' => $member->is($user),
                'customPermissions' => is_array($customPerms) ? array_values($customPerms) : null,
                'effectivePermissions' => array_map(
                    static fn (Permission $p): string => $p->value,
                    $member->effectivePermissions($team),
                ),
                'restrictToAssignedSites' => (bool) $member->membership->getAttribute('restrict_to_assigned_sites'),
                'assignedAppUlids' => $assignedUlids,
            ];
        })->values()->all();

        $teamApps = $teamAppsCollection->map(fn (Application $a): array => [
            'ulid' => $a->ulid,
            'name' => $a->name,
            'slug' => $a->slug,
            'serverName' => $a->server?->name ?? '—',
            'typeLabel' => ($a->effectiveType() ?? $a->type)->label(),
        ])->values()->all();

        $availablePermissions = array_map(
            static fn (Permission $p): array => [
                'value' => $p->value,
                'label' => $p->label(),
                'description' => $p->description(),
            ],
            $user->roleOn($team) === TeamRole::Owner ? Permission::cases() : Permission::delegatable(),
        );

        $rolePermissions = [];
        foreach (TeamRole::cases() as $r) {
            $rolePermissions[$r->value] = array_map(static fn (Permission $p): string => $p->value, $r->permissions());
        }

        $canManage = Gate::allows('manageMembers', $team);

        $invitations = $canManage
            ? TeamInvitation::query()->where('team_id', $team->id)->latest()->get()
                ->map(fn (TeamInvitation $invitation): array => [
                    'ulid' => $invitation->ulid,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'expiresAt' => $invitation->expires_at->toIso8601String(),
                    'expired' => $invitation->isExpired(),
                    'acceptUrl' => route('invitations.show', $invitation),
                ])->values()->all()
            : [];

        $serversQuery = Server::withoutTeamScope()->where('team_id', $team->id)->where('status', '!=', ServerStatus::Deleted);
        $monthlySpend = (float) $serversQuery->clone()->sum('monthly_cost');
        $plan = TeamPlan::for($team);

        $recentActivity = $canManage
            ? AuditLog::query()->where('team_id', $team->id)->with('user')->latest('id')->limit(6)->get()
                ->map(fn (AuditLog $log): array => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'actor' => $log->user?->name ?? 'System',
                    'createdAt' => $log->created_at?->toIso8601String(),
                ])->values()->all()
            : [];

        return Inertia::render('teams/settings', [
            'team' => [
                'ulid' => $team->ulid,
                'name' => $team->name,
                'personal' => $team->personal_team,
                'requireTwoFactor' => $team->require_two_factor,
                'webTerminalEnabled' => $team->web_terminal_enabled,
                'createdAt' => $team->created_at?->toIso8601String(),
            ],
            'stats' => [
                'serversCount' => $serversQuery->clone()->count(),
                'appsCount' => Application::withoutTeamScope()->where('team_id', $team->id)->count(),
                'databasesCount' => DatabaseInstance::withoutTeamScope()->where('team_id', $team->id)->count(),
                'monthlySpend' => number_format($monthlySpend, 2, '.', ''),
                'planName' => $plan->name,
                'memberQuota' => $limits->quota($team, 'members'),
            ],
            'recentActivity' => $recentActivity,
            'youHaveSecondFactor' => $user->hasSecondFactor(),
            'members' => $members,
            'teamApps' => $teamApps,
            'availablePermissions' => $availablePermissions,
            'rolePermissions' => $rolePermissions,
            'invitations' => $invitations,
            'roles' => array_map(fn (TeamRole $role) => $role->value, TeamRole::assignable()),
            'can' => [
                'manageMembers' => $canManage,
                'updateTeam' => $canManage,
                'manageBilling' => Gate::allows('manageBilling', $team),
                'manageProviders' => Gate::allows('manageProviders', $team),
                'deleteTeam' => Gate::allows('delete', $team),
                'makeOwners' => $user->roleOn($team) === TeamRole::Owner,
            ],
        ]);
    }

    public function update(Request $request, Team $team, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $name = trim($data['name']);
        $previous = $team->name;
        $team->forceFill(['name' => $name])->save();
        $audit->record('team.renamed', $team, ['from' => $previous, 'to' => $name]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Team renamed to {$name}."]);

        return back();
    }

    /** Require every member to use two-factor authentication or a passkey on this team. */
    public function updateTwoFactor(Request $request, Team $team, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);

        $required = $request->validate(['required' => ['required', 'boolean']])['required'];

        /** @var User $user */
        $user = $request->user();
        if ($required && ! $user->hasSecondFactor()) {
            throw ValidationException::withMessages([
                'required' => "Set up two-factor authentication or a passkey for your own account first, so you don't lock yourself out.",
            ]);
        }

        $team->forceFill(['require_two_factor' => (bool) $required])->save();
        $audit->record($required ? 'team.two_factor_required' : 'team.two_factor_optional', $team);

        Inertia::flash('toast', ['type' => 'success', 'message' => $required
            ? 'Members now need two-factor authentication or a passkey to use this team.'
            : 'Two-factor authentication is now optional for members.']);

        return back();
    }

    /**
     * Turn the browser terminal and one-shot consoles on or off for this team. Turning it off
     * also asks every open terminal to close; their keystrokes are refused from then on.
     */
    public function updateWebTerminal(Request $request, Team $team, AuditLogger $audit, TerminalMailbox $mailbox): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);

        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $team->forceFill(['web_terminal_enabled' => $enabled])->save();
        $audit->record($enabled ? 'team.web_terminal_enabled' : 'team.web_terminal_disabled', $team);

        if (! $enabled) {
            TerminalSession::withoutTeamScope()->where('team_id', $team->id)->whereIn('status', TerminalSession::ACTIVE)
                ->pluck('ulid')->each(fn (string $ulid) => $mailbox->push($ulid, ['t' => 'x']));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $enabled
            ? 'Members with server access can open terminals in the browser again.'
            : 'The web terminal is off. Open terminals are closing.']);

        return back();
    }

    public function destroy(Team $team, DeleteTeam $deleteTeam): RedirectResponse
    {
        Gate::authorize('delete', $team);

        $deleteTeam->handle($team);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Team {$team->name} deleted."]);

        return to_route('dashboard');
    }
}

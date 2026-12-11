<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Teams\Actions\ChangeMemberRole;
use App\Domains\Teams\Actions\RemoveMember;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    public function update(Request $request, Team $team, User $member, ChangeMemberRole $changeMemberRole): RedirectResponse
    {
        Gate::authorize('view', $team);
        abort_unless($member->belongsToTeam($team), 404);

        $validated = $request->validate(['role' => ['required', Rule::enum(TeamRole::class)]]);
        $role = TeamRole::from($validated['role']);

        Gate::authorize('updateMember', [$team, $member, $role]);

        $changeMemberRole->handle($team, $member, $role);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Role updated.']);

        return back();
    }

    public function updateAccess(
        Request $request,
        Team $team,
        User $member,
        ChangeMemberRole $changeMemberRole,
        AuditLogger $audit,
    ): RedirectResponse {
        Gate::authorize('view', $team);
        Gate::authorize('manageMembers', $team);
        abort_unless($member->belongsToTeam($team), 404);

        /** @var User $actor */
        $actor = $request->user();
        $memberRole = $member->roleOn($team);
        if ($memberRole === TeamRole::Owner) {
            return back()->withErrors(['member' => 'Team owners always have full access and cannot be restricted.']);
        }

        $allowedPermValues = array_map(
            static fn (Permission $p): string => $p->value,
            $actor->roleOn($team) === TeamRole::Owner ? Permission::cases() : Permission::delegatable(),
        );

        $validated = $request->validate([
            'role' => ['sometimes', 'required', Rule::enum(TeamRole::class)],
            'use_custom_permissions' => ['required', 'boolean'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in($allowedPermValues)],
            'restrict_to_assigned_sites' => ['required', 'boolean'],
            'assigned_app_ulids' => ['nullable', 'array'],
            'assigned_app_ulids.*' => ['string', 'size:26'],
        ]);

        if (isset($validated['role'])) {
            $newRole = TeamRole::from($validated['role']);
            if ($newRole !== $memberRole) {
                Gate::authorize('updateMember', [$team, $member, $newRole]);
                $changeMemberRole->handle($team, $member, $newRole);
                $memberRole = $newRole;
            }
        }

        $useCustom = (bool) $validated['use_custom_permissions'];
        $permissions = $useCustom
            ? array_values(array_unique(array_map('strval', $validated['permissions'] ?? [])))
            : null;
        $restrictSites = (bool) $validated['restrict_to_assigned_sites'];

        $appIds = [];
        if ($restrictSites && ! empty($validated['assigned_app_ulids'])) {
            $appIds = Application::withoutTeamScope()
                ->where('team_id', $team->id)
                ->whereIn('ulid', $validated['assigned_app_ulids'])
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        }

        DB::transaction(function () use ($team, $member, $permissions, $restrictSites, $appIds): void {
            DB::table('team_members')
                ->where('team_id', $team->id)
                ->where('user_id', $member->id)
                ->update([
                    'permissions' => $permissions !== null ? json_encode($permissions) : null,
                    'restrict_to_assigned_sites' => $restrictSites,
                    'updated_at' => now(),
                ]);

            DB::table('team_member_applications')
                ->where('team_id', $team->id)
                ->where('user_id', $member->id)
                ->delete();

            if ($restrictSites && $appIds !== []) {
                $now = now();
                $rows = array_map(static fn (int $appId): array => [
                    'team_id' => $team->id,
                    'user_id' => $member->id,
                    'application_id' => $appId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $appIds);

                DB::table('team_member_applications')->insert($rows);
            }
        });

        $audit->record('team.member_access_updated', $team, [
            'member' => $member->ulid,
            'role' => $memberRole?->value,
            'custom_permissions' => $permissions,
            'restrict_to_assigned_sites' => $restrictSites,
            'assigned_sites_count' => count($appIds),
        ], $team);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Access and site assignments updated for {$member->name}."]);

        return back();
    }

    public function destroy(Request $request, Team $team, User $member, RemoveMember $removeMember): RedirectResponse
    {
        Gate::authorize('view', $team);
        abort_unless($member->belongsToTeam($team), 404);
        Gate::authorize('removeMember', [$team, $member]);

        $removeMember->handle($team, $member);

        if ($member->is($request->user())) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "You left {$team->name}."]);

            return to_route('dashboard');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Member removed.']);

        return back();
    }
}

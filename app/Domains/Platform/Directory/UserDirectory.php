<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use App\Domains\Audit\Models\SecurityEvent;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamMember;
use App\Models\User;

/** Every user on the platform, for the super admin. */
final class UserDirectory
{
    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function list(?string $q): array
    {
        $query = User::query()->withCount('teams')->latest('created_at')->latest('id');

        if ($q !== null) {
            $query->where(fn ($w) => $w->where('name', 'like', Page::like($q))->orWhere('email', 'like', Page::like($q)));
        }

        return Page::paginate($query, fn (User $user): array => [
            'ulid' => $user->ulid,
            'name' => $user->name,
            'email' => $user->email,
            'verified' => $user->email_verified_at !== null,
            'twoFactor' => $user->two_factor_confirmed_at !== null,
            'superAdmin' => $user->is_super_admin,
            'suspended' => $user->isSuspended(),
            'teams' => (int) $user->getAttribute('teams_count'),
            'createdAt' => $user->created_at?->toIso8601String(),
        ]);
    }

    /** @return array<string, mixed> */
    public function detail(User $user): array
    {
        $teams = $user->teams()->orderBy('name')->get();
        $servers = Server::withoutTeamScope()->whereIn('team_id', $teams->modelKeys())
            ->selectRaw('team_id, count(*) as aggregate')->groupBy('team_id')->pluck('aggregate', 'team_id');

        return [
            'ulid' => $user->ulid,
            'name' => $user->name,
            'email' => $user->email,
            'verified' => $user->email_verified_at !== null,
            'twoFactor' => $user->two_factor_confirmed_at !== null,
            'superAdmin' => $user->is_super_admin,
            'suspended' => $user->isSuspended(),
            'suspendedAt' => $user->suspended_at?->toIso8601String(),
            'suspensionReason' => $user->suspension_reason,
            'createdAt' => $user->created_at?->toIso8601String(),
            'teams' => $teams->map(fn (Team $team): array => [
                'ulid' => $team->ulid,
                'name' => $team->name,
                'role' => $team->getRelationValue('membership') instanceof TeamMember ? $team->getRelationValue('membership')->role->value : null,
                'owner' => $team->owner_id === $user->id,
                'servers' => (int) ($servers[$team->id] ?? 0),
                'plan' => TeamPlan::for($team)->name,
            ])->values()->all(),
            'securityEvents' => SecurityEvent::query()->where('user_id', $user->id)->latest('created_at')->latest('id')->limit(20)->get()
                ->map(fn (SecurityEvent $event): array => [
                    'type' => $event->type,
                    'ip' => $event->ip,
                    'at' => $event->created_at->toIso8601String(),
                ])->values()->all(),
        ];
    }
}

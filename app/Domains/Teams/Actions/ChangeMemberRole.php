<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Exceptions\LastOwnerException;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ChangeMemberRole
{
    public function __construct(
        private readonly TeamRepository $teams,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Authorization (who may change whom) is the caller's job via TeamPolicy::updateMember.
     *
     * @throws LastOwnerException when demoting the only owner
     */
    public function handle(Team $team, User $member, TeamRole $role): void
    {
        DB::transaction(function () use ($team, $member, $role): void {
            // Serialise ownership changes per team: concurrent demotions must not both see 2 owners.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $previous = $member->roleOn($team);
            $isDemotingOwner = $previous === TeamRole::Owner && $role !== TeamRole::Owner;

            if ($isDemotingOwner && $this->teams->ownersOf($team)->count() <= 1) {
                throw new LastOwnerException;
            }

            $team->members()->updateExistingPivot($member->id, ['role' => $role->value]);

            $this->audit->record('team.member_role_changed', $member, ['role' => [$previous?->value, $role->value]], $team);
        });
    }
}

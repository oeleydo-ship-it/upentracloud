<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Notifications\Services\NotificationChannels;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Exceptions\LastOwnerException;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RemoveMember
{
    public function __construct(
        private readonly TeamRepository $teams,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Removes a member (or lets a member leave). Authorization is the caller's job
     * via TeamPolicy::removeMember. The removed user is moved back to their personal team.
     *
     * @throws LastOwnerException when removing the only owner
     */
    public function handle(Team $team, User $member): void
    {
        DB::transaction(function () use ($team, $member): void {
            // Serialise ownership changes per team: concurrent demotions must not both see 2 owners.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            if ($member->roleOn($team) === TeamRole::Owner && $this->teams->ownersOf($team)->count() <= 1) {
                throw new LastOwnerException;
            }

            $team->members()->detach($member->id);
            app(NotificationChannels::class)->remove($team, $member);

            $this->audit->record('team.member_removed', $member, ['email' => $member->email], $team);

            if ($member->current_team_id === $team->id) {
                $member->forceFill(['current_team_id' => $this->teams->personalTeamOf($member)->id])->save();
            }
        });
    }
}

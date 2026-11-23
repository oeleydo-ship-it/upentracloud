<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\TeamBilling;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DeleteTeam
{
    public function __construct(
        private readonly TeamRepository $teams,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Deletes a (non-personal) team. Members who were working in it are moved
     * back to their personal team. Authorization via TeamPolicy::delete.
     */
    public function handle(Team $team): void
    {
        if ($team->personal_team) {
            throw new InvalidArgumentException('Personal teams cannot be deleted.');
        }

        TeamBilling::ensureDeletable($team);

        DB::transaction(function () use ($team): void {
            User::query()->where('current_team_id', $team->id)->each(function (User $user): void {
                $user->forceFill(['current_team_id' => $this->teams->personalTeamOf($user)->id])->save();
            });

            // Recorded without a team id: the team row is about to disappear.
            $this->audit->record('team.deleted', null, ['team' => $team->ulid, 'name' => $team->name]);

            $team->delete();
        });
    }
}

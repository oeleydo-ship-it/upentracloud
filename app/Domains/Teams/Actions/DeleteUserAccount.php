<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Billing\Services\TeamBilling;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a user without destroying or orphaning teams other people rely on:
 *  - refuses while the user is the only owner of a team that has other members;
 *  - deletes teams where the user is the only member (including their personal team,
 *    whose other members are moved back to their own personal teams);
 *  - hands `owner_id` of surviving teams to another owner.
 */
final class DeleteUserAccount
{
    public function __construct(private readonly TeamRepository $teams) {}

    /**
     * Fails if the user is still the only owner of a team that has other members.
     * Call before logging the user out so the error can be shown.
     *
     * @throws ValidationException
     */
    public function ensureDeletable(User $user, string $errorKey = 'password'): void
    {
        foreach ($user->teams()->get() as $team) {
            // Teams deleted with the account (the personal one, solo teams) must not be billed.
            if ($team->owner_id === $user->id && $team->members()->whereKeyNot($user->id)->doesntExist()) {
                TeamBilling::ensureDeletable($team, $errorKey);
            }

            if ($team->personal_team && $team->owner_id === $user->id) {
                continue;
            }

            $others = $team->members()->whereKeyNot($user->id)->count();
            $isLastOwner = $user->roleOn($team) === TeamRole::Owner && $this->teams->ownersOf($team)->count() <= 1;

            if ($others > 0 && $isLastOwner) {
                throw ValidationException::withMessages([
                    $errorKey => "You are the only owner of {$team->name}. Make someone else an owner or delete the team first.",
                ]);
            }
        }
    }

    /**
     * @throws ValidationException when the user is the last owner of a shared team
     */
    public function handle(User $user, string $errorKey = 'password'): void
    {
        DB::transaction(function () use ($user, $errorKey): void {
            // Lock the user's teams so a concurrent role change can't slip between check and delete.
            $created = Team::query()->where('owner_id', $user->id)->lockForUpdate()->get();
            $memberOf = $user->teams()->lockForUpdate()->get();

            $this->ensureDeletable($user, $errorKey);

            foreach ($created->merge($memberOf)->unique('id') as $team) {
                $this->settle($team, $user);
            }

            $user->delete();
        });
    }

    private function settle(Team $team, User $leaving): void
    {
        $remaining = $team->members()->whereKeyNot($leaving->id)->get();

        if ($team->personal_team && $team->owner_id === $leaving->id || $remaining->isEmpty()) {
            User::query()->where('current_team_id', $team->id)->whereKeyNot($leaving->id)
                ->each(function (User $member): void {
                    $member->forceFill(['current_team_id' => $this->teams->personalTeamOf($member)->id])->save();
                });

            $team->delete();

            return;
        }

        if ($team->owner_id === $leaving->id) {
            $newOwner = $this->teams->ownersOf($team)->firstWhere('id', '!=', $leaving->id) ?? $remaining->first();
            $team->forceFill(['owner_id' => $newOwner->id])->save();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

final class AcceptInvitation
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(TeamInvitation $invitation, User $user, string $plainToken): Team
    {
        if (! $invitation->matchesToken($plainToken)) {
            throw new AccessDeniedHttpException('This invitation link is not valid. Ask a team admin to send a new one.');
        }

        if ($invitation->isExpired()) {
            throw new GoneHttpException('This invitation has expired. Ask a team admin to send a new one.');
        }

        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            throw new AccessDeniedHttpException(
                "This invitation was sent to {$invitation->email}. Sign in with that email to accept it.",
            );
        }

        return DB::transaction(function () use ($invitation, $user): Team {
            $team = $invitation->team;

            if (! $user->belongsToTeam($team)) {
                $team->members()->attach($user->id, ['role' => $invitation->role->value]);
            }

            $user->forceFill(['current_team_id' => $team->id])->save();
            $invitation->delete();

            $this->audit->record('team.invitation_accepted', $user, ['role' => $invitation->role->value], $team);

            return $team;
        });
    }
}

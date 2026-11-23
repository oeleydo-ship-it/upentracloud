<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Notifications\Services\NotificationChannels;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AcceptInvitation
{
    public const INVALID = 'This invitation link is not valid. Ask a team admin to send a new one.';

    public const EXPIRED = 'This invitation has expired. Ask a team admin to send a new one.';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Why this user can't accept this invitation with this token, or null if they can.
     * Shown on the invitation page before they click and returned as a form error after.
     */
    public function problemFor(TeamInvitation $invitation, User $user, string $plainToken): ?string
    {
        return match (true) {
            ! $invitation->matchesToken($plainToken) => self::INVALID,
            $invitation->isExpired() => self::EXPIRED,
            Str::lower($user->email) !== Str::lower($invitation->email) => "This invitation was sent to {$invitation->email}. Sign in with that email to accept it.",
            default => null,
        };
    }

    /**
     * @throws ValidationException (key "token") when the invitation can't be accepted
     */
    public function handle(TeamInvitation $invitation, User $user, string $plainToken): Team
    {
        return DB::transaction(function () use ($invitation, $user, $plainToken): Team {
            // Lock so a double submit can't attach the member twice.
            $locked = TeamInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();

            $problem = $locked === null ? self::INVALID : $this->problemFor($locked, $user, $plainToken);

            if ($problem !== null || $locked === null) {
                throw ValidationException::withMessages(['token' => $problem ?? self::INVALID]);
            }

            $team = $locked->team;

            if (! $user->belongsToTeam($team)) {
                app(PlanLimitGuard::class)->ensure($team, 'joining');
                $team->members()->attach($user->id, ['role' => $locked->role->value]);
                app(NotificationChannels::class)->ensureDefaults($team, $user);
            }

            $user->forceFill(['current_team_id' => $team->id])->save();
            $locked->delete();

            $this->audit->record('team.invitation_accepted', $user, ['role' => $locked->role->value], $team);

            return $team;
        });
    }
}

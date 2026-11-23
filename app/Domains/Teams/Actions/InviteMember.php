<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Mail\TeamInvitationMail;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class InviteMember
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Invite (or re-invite) an email address. Re-inviting replaces the token and resets the expiry.
     * Authorization is the caller's job via TeamPolicy::manageMembers.
     */
    public function handle(Team $team, User $by, string $email, TeamRole $role): TeamInvitation
    {
        if ($role === TeamRole::Owner) {
            throw new InvalidArgumentException('Invitations cannot grant the owner role.');
        }

        $email = Str::lower(trim($email));

        if ($team->members()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'This person is already a member of the team.']);
        }

        $plainToken = Str::random(40);

        $invitation = DB::transaction(function () use ($team, $by, $email, $role, $plainToken): TeamInvitation {
            app(PlanLimitGuard::class)->ensure($team, 'members', $email);

            return TeamInvitation::query()->updateOrCreate(
                ['team_id' => $team->id, 'email' => $email],
                [
                    'invited_by' => $by->id,
                    'role' => $role,
                    'token_hash' => TeamInvitation::hashToken($plainToken),
                    'expires_at' => now()->addDays(TeamInvitation::TTL_DAYS),
                ],
            );
        });

        $invitation->setRelation('team', $team);

        Mail::to($email)->send(new TeamInvitationMail($invitation, $plainToken));

        $this->audit->record('team.member_invited', $invitation, ['email' => $email, 'role' => $role->value], $team);

        return $invitation;
    }
}

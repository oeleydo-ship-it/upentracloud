<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Illuminate\Validation\ValidationException;

/**
 * Deleting a team removes its local subscription and servers, but not what Stripe and the
 * provider keep charging: the subscription would bill on with no way left to cancel it,
 * and managed VMs would run on at Upentra's cost. So a billed team can't be deleted.
 */
final class TeamBilling
{
    /** @throws ValidationException */
    public static function ensureDeletable(Team $team, string $errorKey = 'team'): void
    {
        $subscribed = $team->subscription('default')?->valid() === true;
        $managed = Server::withoutTeamScope()->where('team_id', $team->id)->where('mode', ServerMode::Managed)
            ->whereNotIn('status', [ServerStatus::Deleting, ServerStatus::Deleted])->exists();

        if ($subscribed || $managed) {
            throw ValidationException::withMessages([
                $errorKey => "{$team->name} still has a subscription or managed servers. Cancel the subscription in Billing and delete its managed servers first.",
            ]);
        }
    }
}

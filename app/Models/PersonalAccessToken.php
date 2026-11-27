<?php

declare(strict_types=1);

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * Sanctum token that also records the one team it acts for (see ResolveCurrentTeam).
 *
 * @property int|null $team_id
 */
class PersonalAccessToken extends SanctumPersonalAccessToken {}

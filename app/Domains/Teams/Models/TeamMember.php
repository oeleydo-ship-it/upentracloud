<?php

declare(strict_types=1);

namespace App\Domains\Teams\Models;

use App\Domains\Teams\Enums\TeamRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property int $team_id
 * @property int $user_id
 * @property TeamRole $role
 */
class TeamMember extends Pivot
{
    protected $table = 'team_members';

    public $incrementing = true;

    protected function casts(): array
    {
        return ['role' => TeamRole::class];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Teams\Models;

use App\Domains\Teams\Enums\TeamRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property int $team_id
 * @property int $user_id
 * @property TeamRole $role
 * @property list<string>|null $permissions
 * @property bool $restrict_to_assigned_sites
 */
class TeamMember extends Pivot
{
    protected $table = 'team_members';

    public $incrementing = true;

    protected function casts(): array
    {
        return [
            'role' => TeamRole::class,
            'permissions' => 'array',
            'restrict_to_assigned_sites' => 'boolean',
        ];
    }
}

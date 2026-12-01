<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Models;

use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;

/**
 * A member muted a server: no email and no in-app notices about it for them.
 *
 * @property int $id
 * @property int $team_id
 * @property int $user_id
 * @property int $server_id
 */
class NotificationMute extends Model
{
    use BelongsToTeam;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];
}

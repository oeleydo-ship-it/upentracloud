<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One in-app notice for one member.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $user_id
 * @property string $event
 * @property string $severity critical|warning|info
 * @property string $title
 * @property string|null $body
 * @property string|null $url
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 */
class InboxNotice extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const UPDATED_AT = null;

    public const KEEP_READ_DAYS = 90;

    public const KEEP_DAYS = 180;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime'];
    }
}

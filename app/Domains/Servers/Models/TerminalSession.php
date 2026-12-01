<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property int $user_id
 * @property string $status starting|open|closed|failed
 * @property int $cols
 * @property int $rows
 * @property Carbon|null $started_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 * @property Carbon|null $created_at
 * @property-read Server $server
 * @property-read User $user
 */
class TerminalSession extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const ACTIVE = ['starting', 'open'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'cols' => 'integer', 'rows' => 'integer'];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}

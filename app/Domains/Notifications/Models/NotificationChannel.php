<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Where a team's notifications go. Email channels point at a team member, so only
 * members are ever mailed and a removed member stops receiving them.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property string $type email|slack|discord|telegram
 * @property int|null $user_id
 * @property array<string, mixed>|null $config
 * @property-read User|null $user
 * @property-read Collection<int, NotificationSubscription> $subscriptions
 */
class NotificationChannel extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'type', 'user_id', 'config'];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return ['config' => 'encrypted:array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<NotificationSubscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(NotificationSubscription::class);
    }
}

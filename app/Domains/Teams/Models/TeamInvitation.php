<?php

declare(strict_types=1);

namespace App\Domains\Teams\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Enums\TeamRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $invited_by
 * @property string $email
 * @property TeamRole $role
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property-read Team $team
 */
class TeamInvitation extends Model
{
    use HasPublicUlid;

    public const TTL_DAYS = 7;

    protected $fillable = ['team_id', 'invited_by', 'email', 'role', 'token_hash', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'role' => TeamRole::class,
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function matchesToken(string $plainToken): bool
    {
        return hash_equals($this->token_hash, self::hashToken($plainToken));
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }
}

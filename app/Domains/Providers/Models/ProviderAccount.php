<?php

declare(strict_types=1);

namespace App\Domains\Providers\Models;

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Models\Team;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A cloud provider API credential. `team_id = null` marks a platform account used
 * for managed servers. Not team-scoped: reach it only through ProviderAccountRepository.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $team_id
 * @property ProviderType $type
 * @property string $name
 * @property array<string, string> $credentials
 * @property Carbon|null $last_validated_at
 */
class ProviderAccount extends Model
{
    use HasPublicUlid;

    protected $fillable = ['team_id', 'type', 'name', 'credentials', 'last_validated_at'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'type' => ProviderType::class,
            'credentials' => 'encrypted:array',
            'last_validated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function isPlatform(): bool
    {
        return $this->team_id === null;
    }

    public function token(): string
    {
        return (string) ($this->credentials['token'] ?? '');
    }
}

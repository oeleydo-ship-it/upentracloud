<?php

declare(strict_types=1);

namespace App\Domains\Backups\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * S3, Cloudflare R2, or Backblaze B2 destination for team backups.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property string $name
 * @property string $driver s3|r2|b2
 * @property string $bucket
 * @property string|null $region
 * @property string|null $endpoint
 * @property array<string, mixed> $credentials
 * @property Carbon $created_at
 */
class BackupDestination extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'name', 'driver', 'bucket', 'region', 'endpoint', 'credentials'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array'];
    }

    /**
     * @return HasMany<BackupSchedule, $this>
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(BackupSchedule::class);
    }
}

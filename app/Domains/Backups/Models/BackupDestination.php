<?php

declare(strict_types=1);

namespace App\Domains\Backups\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * S3, Cloudflare R2, Backblaze B2, Wasabi or custom S3-compatible destination for team backups.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property string $name
 * @property string $driver s3|r2|b2|wasabi|custom
 * @property string $bucket
 * @property string|null $region
 * @property string|null $endpoint
 * @property array<string, mixed> $credentials
 * @property string|null $encryption_key
 * @property Carbon $created_at
 */
class BackupDestination extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'name', 'driver', 'bucket', 'region', 'endpoint', 'credentials'];

    protected $hidden = ['credentials', 'encryption_key'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'encryption_key' => 'encrypted'];
    }

    /** The key backups to this destination are encrypted with, created on first use. */
    public function encryptionKey(): string
    {
        if ($this->encryption_key === null || $this->encryption_key === '') {
            $this->forceFill(['encryption_key' => base64_encode(random_bytes(48))])->save();
        }

        return (string) $this->encryption_key;
    }

    /**
     * @return HasMany<BackupSchedule, $this>
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(BackupSchedule::class);
    }
}

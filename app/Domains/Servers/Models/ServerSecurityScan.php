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
 * @property int|null $scanned_by
 * @property string $status completed|failed
 * @property int|null $score
 * @property list<array{key: string, label: string, status: string, severity: string, detail: string}>|null $checks
 * @property array<string, mixed>|null $details
 * @property string|null $error
 * @property Carbon $created_at
 * @property-read User|null $scannedBy
 */
class ServerSecurityScan extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const UPDATED_AT = null;

    /** Scans kept per server. */
    public const KEEP = 20;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['checks' => 'array', 'details' => 'array', 'created_at' => 'datetime', 'score' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function scannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scanned_by');
    }
}

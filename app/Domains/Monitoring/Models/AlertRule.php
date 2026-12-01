<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Models;

use App\Domains\Monitoring\Enums\AlertMetric;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A per-server threshold: open an alert when the metric's average over the last
 * `duration_minutes` reaches `threshold`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property AlertMetric $metric
 * @property string $threshold
 * @property int $duration_minutes
 * @property AlertSeverity $severity
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property-read Server $server
 */
class AlertRule extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'server_id', 'metric', 'threshold', 'duration_minutes', 'severity', 'enabled'];

    protected function casts(): array
    {
        return [
            'metric' => AlertMetric::class,
            'severity' => AlertSeverity::class,
            'enabled' => 'boolean',
            'duration_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    public function fingerprint(): string
    {
        return "rule:{$this->id}";
    }
}

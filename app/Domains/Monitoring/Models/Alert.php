<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Models;

use App\Domains\Monitoring\Enums\AlertMetric;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Enums\AlertStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One incident. `fingerprint` identifies what fired (a rule, or a server being offline) so
 * repeats update the same unresolved alert instead of creating new ones.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property int|null $alert_rule_id
 * @property string $type metric|offline
 * @property AlertMetric|null $metric
 * @property AlertSeverity $severity
 * @property AlertStatus $status
 * @property string $title
 * @property string|null $message
 * @property string|null $value
 * @property string $fingerprint
 * @property int $occurrences
 * @property Carbon $opened_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $acknowledged_at
 * @property int|null $acknowledged_by
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property Carbon|null $last_notified_at
 * @property-read Server $server
 * @property-read User|null $acknowledgedBy
 * @property-read User|null $resolvedBy
 */
class Alert extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const TYPE_METRIC = 'metric';

    public const TYPE_OFFLINE = 'offline';

    /** The server is short of memory (read over SSH before an install, or while it stopped reporting). */
    public const TYPE_MEMORY = 'memory';

    /** The agent went quiet but the server isn't marked offline yet (busy, or mid-install). */
    public const TYPE_UNRESPONSIVE = 'unresponsive';

    /** The server is up (its agent reports) but its SSH port doesn't accept connections. */
    public const TYPE_SSH_UNREACHABLE = 'ssh_unreachable';

    /** An app's public address stopped answering (CheckDomainUptime). */
    public const TYPE_APP_DOWN = 'app_down';

    /** A WordPress app has a vulnerability or its security scans keep failing (WordPress Security). */
    public const TYPE_WORDPRESS_SECURITY = 'wordpress_security';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'metric' => AlertMetric::class,
            'severity' => AlertSeverity::class,
            'status' => AlertStatus::class,
            'occurrences' => 'integer',
            'opened_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'last_notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Billable or tracked usage. `managed_hour`: one row per managed server per hour, in
 * cents, reported to Stripe once. `bandwidth`: bytes per server per day, tracked only.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $server_id
 * @property string $kind managed_hour|bandwidth
 * @property string $period YYYY-MM
 * @property Carbon|null $hour_at
 * @property int $quantity
 * @property int $amount_cents
 * @property Carbon|null $reported_at
 */
class UsageRecord extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const MANAGED_HOUR = 'managed_hour';

    public const BANDWIDTH = 'bandwidth';

    protected $fillable = ['team_id', 'server_id', 'kind', 'period', 'hour_at', 'quantity', 'amount_cents', 'reported_at'];

    protected function casts(): array
    {
        return [
            'hour_at' => 'datetime',
            'reported_at' => 'datetime',
            'quantity' => 'integer',
            'amount_cents' => 'integer',
        ];
    }
}

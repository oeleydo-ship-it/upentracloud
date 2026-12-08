<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Billable or tracked usage. `managed_hour`: one row per managed server per hour, the
 * amount in units of $0.00001 (UNITS_PER_DOLLAR), reported to Stripe once. `bandwidth`:
 * bytes per server per day, tracked only.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $server_id
 * @property string $kind managed_hour|bandwidth
 * @property string $period YYYY-MM
 * @property Carbon|null $hour_at
 * @property int $quantity
 * @property int $amount units of $0.00001
 * @property Carbon|null $reported_at
 */
class UsageRecord extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const MANAGED_HOUR = 'managed_hour';

    public const BANDWIDTH = 'bandwidth';

    /** One row per boosted build: quantity = minutes, amount = billed units after free minutes. */
    public const BUILD_BOOST = 'build_boost';

    /** Usage amounts are in hundred-thousandths of a dollar. */
    public const UNITS_PER_DOLLAR = 100000;

    protected $fillable = ['team_id', 'server_id', 'kind', 'period', 'hour_at', 'quantity', 'amount', 'reported_at'];

    protected function casts(): array
    {
        return [
            'hour_at' => 'datetime',
            'reported_at' => 'datetime',
            'quantity' => 'integer',
            'amount' => 'integer',
        ];
    }
}

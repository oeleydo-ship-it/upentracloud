<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An aggregate of a server's metrics over a 5-minute or 1-hour bucket.
 *
 * @property int $id
 * @property int $server_id
 * @property string $resolution 5m|1h
 * @property Carbon $bucket_at
 * @property string $cpu_avg
 * @property string $cpu_max
 * @property int $memory_used_avg_mb
 * @property int $memory_total_mb
 * @property string $disk_used_gb
 * @property string $disk_total_gb
 * @property int $net_rx_bps
 * @property int $net_tx_bps
 */
class ServerMetricRollup extends Model
{
    public const FIVE_MINUTES = '5m';

    public const HOUR = '1h';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['bucket_at' => 'datetime'];
    }
}

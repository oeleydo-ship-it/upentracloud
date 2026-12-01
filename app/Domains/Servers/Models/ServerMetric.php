<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property Carbon $recorded_at
 * @property string $cpu_percent
 * @property string $load1
 * @property int $memory_used_mb
 * @property int $memory_total_mb
 * @property string $disk_used_gb
 * @property string $disk_total_gb
 * @property int $net_rx_bytes
 * @property int $net_tx_bytes
 * @property string|null $load5
 * @property string|null $load15
 * @property int|null $swap_used_mb
 * @property int|null $swap_total_mb
 * @property int|null $disk_read_bytes
 * @property int|null $disk_write_bytes
 * @property int|null $processes
 * @property int|null $uptime_seconds
 */
class ServerMetric extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime'];
    }
}

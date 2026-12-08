<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One request to an app's address by CheckDomainUptime. Kept 30 days (PruneUptimeChecks).
 *
 * @property int $id
 * @property int $domain_id
 * @property int $application_id
 * @property Carbon $checked_at
 * @property bool $up
 * @property int|null $status_code
 * @property int|null $response_ms
 * @property string|null $error
 */
class UptimeCheck extends Model
{
    public $timestamps = false;

    protected $fillable = ['domain_id', 'application_id', 'checked_at', 'up', 'status_code', 'response_ms', 'error'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'up' => 'boolean', 'status_code' => 'integer', 'response_ms' => 'integer'];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Domains\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $application_id
 * @property string $hostname
 * @property string $kind platform|custom
 * @property bool $is_primary
 * @property Carbon|null $verified_at
 * @property bool $behind_cloudflare DNS resolved to Cloudflare's proxy at the last verification
 * @property string|null $verification_token ownership proof for proxied domains (HTTP or TXT)
 * @property string $certificate_status none|pending|issued|failed
 * @property Carbon|null $certificate_expires_at
 * @property string|null $failure_reason
 * @property Carbon|null $expiry_notified_at
 * @property string|null $uptime_status up|down, or null before the first check
 * @property Carbon|null $uptime_checked_at
 * @property int $uptime_failures failed uptime checks in a row
 * @property-read Application $application
 */
class Domain extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'application_id', 'hostname', 'kind', 'is_primary', 'verified_at', 'certificate_status', 'certificate_expires_at', 'failure_reason', 'expiry_notified_at'];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'verified_at' => 'datetime',
            'behind_cloudflare' => 'boolean',
            'certificate_expires_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'uptime_checked_at' => 'datetime',
            'uptime_failures' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withoutGlobalScopes();
    }
}

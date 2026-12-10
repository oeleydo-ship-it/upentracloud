<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One advisory affecting one installed component of one app.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $application_id
 * @property string $vulnerability_uuid
 * @property string $component_type core|plugin|theme
 * @property string $component_slug
 * @property string|null $component_name
 * @property string|null $installed_version
 * @property string|null $fixed_version
 * @property Severity $severity
 * @property FindingStatus $status
 * @property string|null $ignore_reason
 * @property int|null $ignored_by
 * @property Carbon|null $ignored_at
 * @property Carbon|null $resolved_at
 * @property int|null $first_scan_id
 * @property Carbon $first_detected_at
 * @property Carbon $last_seen_at
 * @property-read WpVulnerability|null $vulnerability
 */
class WpSecurityFinding extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'severity' => Severity::class,
            'status' => FindingStatus::class,
            'ignored_at' => 'datetime',
            'resolved_at' => 'datetime',
            'first_detected_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WpVulnerability, $this> */
    public function vulnerability(): BelongsTo
    {
        return $this->belongsTo(WpVulnerability::class, 'vulnerability_uuid', 'uuid');
    }

    public function alertFingerprint(): string
    {
        return "wp-vuln:{$this->application_id}:{$this->vulnerability_uuid}:{$this->component_type}:{$this->component_slug}";
    }
}

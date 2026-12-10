<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $application_id
 * @property int|null $requested_by
 * @property string $type vulnerability (malware, integrity, container in later phases)
 * @property string $trigger manual|verify (scheduled, deploy in later phases)
 * @property ScanStatus $status
 * @property int $progress
 * @property string|null $stage
 * @property bool $cancel_requested
 * @property array<string, mixed>|null $summary
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
class WpSecurityScan extends Model
{
    use BelongsToTeam, HasPublicUlid;

    public const TYPE_VULNERABILITY = 'vulnerability';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ScanStatus::class,
            'progress' => 'integer',
            'cancel_requested' => 'boolean',
            'summary' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function durationSeconds(): ?int
    {
        return $this->started_at !== null && $this->finished_at !== null
            ? (int) $this->started_at->diffInSeconds($this->finished_at)
            : null;
    }
}

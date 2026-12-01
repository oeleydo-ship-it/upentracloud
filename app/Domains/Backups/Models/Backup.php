<?php

declare(strict_types=1);

namespace App\Domains\Backups\Models;

use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $backup_schedule_id
 * @property int $backup_destination_id
 * @property int $server_id
 * @property int|null $database_instance_id
 * @property string $status pending|running|completed|failed
 * @property int|null $size_bytes
 * @property string|null $storage_path
 * @property string|null $failure_reason
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property string $kind database|files
 * @property string|null $checksum_sha256
 * @property bool $encrypted
 * @property Carbon|null $verified_at
 * @property string|null $restore_status running|completed|failed
 * @property string|null $restore_message
 * @property Carbon|null $restored_at
 * @property-read BackupDestination $destination
 * @property-read Server $server
 * @property-read DatabaseInstance|null $database
 */
class Backup extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = [
        'team_id',
        'backup_schedule_id',
        'backup_destination_id',
        'server_id',
        'database_instance_id',
        'status',
        'size_bytes',
        'storage_path',
        'failure_reason',
        'started_at',
        'finished_at',
        'kind',
        'checksum_sha256',
        'encrypted',
        'verified_at',
        'restore_status',
        'restore_message',
        'restored_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'verified_at' => 'datetime',
            'restored_at' => 'datetime',
            'encrypted' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<BackupDestination, $this>
     */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<DatabaseInstance, $this>
     */
    public function database(): BelongsTo
    {
        return $this->belongsTo(DatabaseInstance::class, 'database_instance_id')->withoutGlobalScopes();
    }
}

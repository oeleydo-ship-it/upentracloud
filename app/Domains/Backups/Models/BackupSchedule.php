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
 * @property int $backup_destination_id
 * @property int $server_id
 * @property int|null $database_instance_id
 * @property string $frequency daily|weekly|hourly
 * @property int $retention_days
 * @property bool $is_active
 * @property bool $encrypt
 * @property Carbon|null $last_run_at
 * @property-read BackupDestination $destination
 * @property-read Server $server
 * @property-read DatabaseInstance|null $database
 */
class BackupSchedule extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = [
        'team_id',
        'backup_destination_id',
        'server_id',
        'database_instance_id',
        'frequency',
        'retention_days',
        'is_active',
        'last_run_at',
        'encrypt',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'encrypt' => 'boolean',
            'last_run_at' => 'datetime',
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

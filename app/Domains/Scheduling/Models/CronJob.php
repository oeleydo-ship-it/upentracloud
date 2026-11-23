<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Database\Factories\CronJobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line in the managed block of the `upentra` crontab.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property int|null $application_id
 * @property string $command
 * @property string $expression
 * @property string|null $description
 * @property-read Server $server
 * @property-read Application|null $application
 */
class CronJob extends Model
{
    /** @use HasFactory<CronJobFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid;

    protected $fillable = ['team_id', 'server_id', 'application_id', 'command', 'expression', 'description'];

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withoutGlobalScopes();
    }

    protected static function newFactory(): CronJobFactory
    {
        return CronJobFactory::new();
    }
}

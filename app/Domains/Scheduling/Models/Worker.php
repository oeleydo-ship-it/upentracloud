<?php

declare(strict_types=1);

namespace App\Domains\Scheduling\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Database\Factories\WorkerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A long-running process kept alive by Supervisor as program `upentra-worker-{id}`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property int|null $application_id
 * @property string $command
 * @property string $directory
 * @property int $processes
 * @property-read Server $server
 * @property-read Application|null $application
 */
class Worker extends Model
{
    /** @use HasFactory<WorkerFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid;

    protected $fillable = ['team_id', 'server_id', 'application_id', 'command', 'directory', 'processes'];

    /** @var array<string, mixed> */
    protected $attributes = ['processes' => 1];

    protected function casts(): array
    {
        return ['processes' => 'integer'];
    }

    public function programName(): string
    {
        return "upentra-worker-{$this->id}";
    }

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

    protected static function newFactory(): WorkerFactory
    {
        return WorkerFactory::new();
    }
}

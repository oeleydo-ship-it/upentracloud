<?php

declare(strict_types=1);

namespace App\Domains\Databases\Models;

use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Database\Factories\DatabaseInstanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A database on a server. The row is the desired state; the server is changed to match it.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property DatabaseEngine $engine
 * @property string $name
 * @property-read Server $server
 */
class DatabaseInstance extends Model
{
    /** @use HasFactory<DatabaseInstanceFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid;

    protected $fillable = ['application_id', 'team_id', 'server_id', 'engine', 'name'];

    protected function casts(): array
    {
        return ['engine' => DatabaseEngine::class];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsToMany<DatabaseUser, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(DatabaseUser::class, 'database_user_grants');
    }

    protected static function newFactory(): DatabaseInstanceFactory
    {
        return DatabaseInstanceFactory::new();
    }
}

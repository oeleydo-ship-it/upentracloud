<?php

declare(strict_types=1);

namespace App\Domains\Databases\Models;

use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Database\Factories\DatabaseUserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A database login. The password is encrypted, never serialised, and shown to a person
 * only once, right after it is created or rotated.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property DatabaseEngine $engine
 * @property string $username
 * @property string $password
 * @property-read Server $server
 */
class DatabaseUser extends Model
{
    /** @use HasFactory<DatabaseUserFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid;

    protected $fillable = ['application_id', 'team_id', 'server_id', 'engine', 'username', 'password'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'engine' => DatabaseEngine::class,
            'password' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsToMany<DatabaseInstance, $this>
     */
    public function databases(): BelongsToMany
    {
        return $this->belongsToMany(DatabaseInstance::class, 'database_user_grants');
    }

    protected static function newFactory(): DatabaseUserFactory
    {
        return DatabaseUserFactory::new();
    }
}

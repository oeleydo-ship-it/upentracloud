<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Point-in-time on-demand VM snapshot for a server.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property string $name
 * @property string $status pending|completed|failed
 * @property Carbon $created_at
 * @property-read Server $server
 */
class ServerSnapshot extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'server_id', 'name', 'status'];

    /** Where a custom server's snapshot archive lives on that server. */
    public function archivePath(): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '-', $this->name) ?: 'snapshot';

        return "/var/backups/upentra/{$safe}.tar.gz";
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }
}

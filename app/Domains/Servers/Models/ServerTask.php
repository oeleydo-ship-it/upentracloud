<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Shared\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One script or command run on a server over SSH (the spec's `jobs` table).
 *
 * @property int $id
 * @property string $ulid
 * @property int $server_id
 * @property int|null $user_id
 * @property string $name
 * @property ServerTaskStatus $status
 * @property int|null $exit_code
 * @property string $output
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class ServerTask extends Model
{
    use HasPublicUlid;

    protected $fillable = ['server_id', 'user_id', 'name', 'status', 'exit_code', 'output', 'started_at', 'finished_at'];

    protected $attributes = ['output' => ''];

    protected function casts(): array
    {
        return [
            'status' => ServerTaskStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}

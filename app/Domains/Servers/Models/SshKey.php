<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-server keypair. The private key is encrypted at rest and never serialised.
 *
 * @property int $id
 * @property int $server_id
 * @property string $public_key
 * @property string $private_key
 * @property string $fingerprint
 */
class SshKey extends Model
{
    protected $fillable = ['server_id', 'public_key', 'private_key', 'fingerprint'];

    protected $hidden = ['private_key'];

    protected function casts(): array
    {
        return ['private_key' => 'encrypted'];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}

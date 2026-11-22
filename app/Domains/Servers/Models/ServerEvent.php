<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property string|null $from_status
 * @property string $to_status
 * @property string|null $message
 * @property Carbon $created_at
 */
class ServerEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['server_id', 'from_status', 'to_status', 'message'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Applications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $environment_id
 * @property string $key
 * @property string $value
 */
class EnvironmentVariable extends Model
{
    protected $fillable = ['environment_id', 'key', 'value'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Providers\Models;

use App\Domains\Providers\Enums\ProviderType;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property ProviderType $provider_type
 * @property string $slug
 * @property string $name
 * @property bool $available
 */
class ProviderRegion extends Model
{
    protected $fillable = ['provider_type', 'slug', 'name', 'available'];

    protected function casts(): array
    {
        return ['provider_type' => ProviderType::class, 'available' => 'boolean'];
    }
}

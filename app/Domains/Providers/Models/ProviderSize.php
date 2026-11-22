<?php

declare(strict_types=1);

namespace App\Domains\Providers\Models;

use App\Domains\Providers\Enums\ProviderType;
use Illuminate\Database\Eloquent\Model;

/**
 * Provider cost per size (never the customer price; markup is phase 5).
 *
 * @property int $id
 * @property ProviderType $provider_type
 * @property string $slug
 * @property string $name
 * @property int $cpus
 * @property int $memory_mb
 * @property int $disk_gb
 * @property string $price_hourly
 * @property string $price_monthly
 * @property string $currency
 * @property list<string> $regions
 * @property bool $available
 */
class ProviderSize extends Model
{
    protected $fillable = [
        'provider_type', 'slug', 'name', 'cpus', 'memory_mb', 'disk_gb',
        'price_hourly', 'price_monthly', 'currency', 'regions', 'available',
    ];

    protected function casts(): array
    {
        return [
            'provider_type' => ProviderType::class,
            'regions' => 'array',
            'available' => 'boolean',
            'price_hourly' => 'decimal:5',
            'price_monthly' => 'decimal:2',
        ];
    }
}

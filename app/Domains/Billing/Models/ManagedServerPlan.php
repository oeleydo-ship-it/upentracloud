<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Shared\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * A managed server sold at a fixed monthly price: one provider size, billed as its own
 * Stripe subscription per server. Separate from the team's platform plan (Plan), which
 * covers own-provider and BYO servers. On sale once active with a Stripe price set.
 *
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property ProviderType $provider_type
 * @property string $size_slug
 * @property string $price_monthly
 * @property string|null $stripe_price_id recurring monthly price
 * @property bool $is_active
 * @property int $sort
 */
class ManagedServerPlan extends Model
{
    use HasPublicUlid;

    protected $fillable = ['name', 'provider_type', 'size_slug', 'price_monthly', 'stripe_price_id', 'is_active', 'sort'];

    protected function casts(): array
    {
        return [
            'provider_type' => ProviderType::class,
            'price_monthly' => 'decimal:2',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** Active, with its Stripe price set. */
    public function purchasable(): bool
    {
        return $this->is_active && $this->stripe_price_id !== null && $this->stripe_price_id !== '';
    }

    public function size(): ?ProviderSize
    {
        return ProviderSize::query()->where('provider_type', $this->provider_type)->where('slug', $this->size_slug)->first();
    }

    public static function forSize(ProviderType $type, string $slug): ?self
    {
        return self::query()->where('provider_type', $type)->where('size_slug', $slug)->where('is_active', true)->first();
    }
}

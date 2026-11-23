<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A subscription plan (spec §9.1). Limits of null mean unlimited. A plan can be bought
 * only once the super admin has set its Stripe price.
 *
 * @property int $id
 * @property string $ulid
 * @property string $slug
 * @property string $name
 * @property int|null $max_servers
 * @property int|null $max_apps
 * @property int|null $max_deploys_per_month
 * @property int|null $max_members
 * @property bool $priority_support
 * @property string|null $price_monthly
 * @property string|null $stripe_price_id
 * @property bool $is_active
 * @property int $sort
 */
class Plan extends Model
{
    use HasPublicUlid;

    public const FREE = 'free';

    protected $fillable = [
        'slug', 'name', 'max_servers', 'max_apps', 'max_deploys_per_month', 'max_members',
        'priority_support', 'price_monthly', 'stripe_price_id', 'is_active', 'sort',
    ];

    protected function casts(): array
    {
        return [
            'max_servers' => 'integer',
            'max_apps' => 'integer',
            'max_deploys_per_month' => 'integer',
            'max_members' => 'integer',
            'priority_support' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    public function purchasable(): bool
    {
        return $this->is_active && $this->stripe_price_id !== null && $this->stripe_price_id !== '';
    }

    public static function free(): self
    {
        return self::query()->where('slug', self::FREE)->firstOrFail();
    }

    /** Keeps a replaced Stripe price mapped to this plan: its existing subscribers stay on it. */
    public function rememberOldPrice(?string $priceId): void
    {
        if ($priceId !== null && $priceId !== '' && $priceId !== $this->stripe_price_id) {
            DB::table('plan_prices')->insertOrIgnore(['plan_id' => $this->id, 'stripe_price_id' => $priceId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}

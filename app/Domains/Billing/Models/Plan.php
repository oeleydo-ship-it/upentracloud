<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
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
 * @property int|null $max_databases
 * @property int|null $max_domains custom domains across the team
 * @property int|null $max_backup_schedules
 * @property int|null $max_backup_retention_days
 * @property bool $hourly_backups
 * @property bool $api_access may create API tokens
 * @property int|null $max_api_tokens unexpired tokens bound to the team
 * @property int $api_requests_per_minute per token
 * @property bool $ip_allowlist may add IP allowlist rules
 * @property bool $priority_support
 * @property string|null $price_monthly
 * @property string|null $stripe_price_id monthly
 * @property string|null $price_yearly
 * @property string|null $yearly_stripe_price_id
 * @property string|null $price_lifetime
 * @property string|null $lifetime_stripe_price_id one-time price: the team keeps the plan for good
 * @property int $trial_days days before the first charge of a team's first subscription; 0 = none
 * @property bool|null $trial_requires_card whether the trial collects a card first; null = platform default
 * @property bool $is_active
 * @property int $sort
 */
class Plan extends Model
{
    use HasPublicUlid;

    public const FREE = 'free';

    public const MONTH = 'month';

    public const YEAR = 'year';

    /** Recurring billing periods. */
    public const INTERVALS = [self::MONTH, self::YEAR];

    /** A free trial without a card: the plan for a while, nothing billed (TeamPlan::interval). */
    public const TRIAL = 'trial';

    /** Paid once, kept for good. */
    public const LIFETIME = 'lifetime';

    /** Every way to buy a plan. */
    public const TERMS = [self::MONTH, self::YEAR, self::LIFETIME];

    protected $fillable = [
        'slug', 'name', 'max_servers', 'max_apps', 'max_deploys_per_month', 'max_members',
        'max_databases', 'max_domains', 'max_backup_schedules', 'max_backup_retention_days', 'hourly_backups',
        'api_access', 'max_api_tokens', 'api_requests_per_minute', 'ip_allowlist', 'priority_support', 'build_boost', 'build_boost_free_minutes', 'price_monthly', 'stripe_price_id',
        'price_yearly', 'yearly_stripe_price_id', 'price_lifetime', 'lifetime_stripe_price_id', 'trial_days', 'trial_requires_card', 'is_active', 'sort',
    ];

    protected function casts(): array
    {
        return [
            'max_servers' => 'integer',
            'max_apps' => 'integer',
            'max_deploys_per_month' => 'integer',
            'max_members' => 'integer',
            'max_databases' => 'integer',
            'max_domains' => 'integer',
            'max_backup_schedules' => 'integer',
            'max_backup_retention_days' => 'integer',
            'hourly_backups' => 'boolean',
            'api_access' => 'boolean',
            'max_api_tokens' => 'integer',
            'api_requests_per_minute' => 'integer',
            'ip_allowlist' => 'boolean',
            'priority_support' => 'boolean',
            'build_boost' => 'boolean',
            'build_boost_free_minutes' => 'integer',
            'price_monthly' => 'decimal:2',
            'price_yearly' => 'decimal:2',
            'price_lifetime' => 'decimal:2',
            'trial_days' => 'integer',
            'trial_requires_card' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** Whether this plan's free trial collects a card in Stripe Checkout first. */
    public function trialRequiresCard(): bool
    {
        return $this->trial_requires_card ?? (bool) app(PlatformSettings::class)->get(PlatformSettingKey::BillingTrialRequiresCard);
    }

    /** On sale for this term (month, year or lifetime): active, with that term's Stripe price set. */
    public function purchasable(string $interval = self::MONTH): bool
    {
        $price = $this->priceId($interval);

        return $this->is_active && $price !== null && $price !== '';
    }

    /** The current Stripe price for this term. */
    public function priceId(string $interval): ?string
    {
        return match ($interval) {
            self::YEAR => $this->yearly_stripe_price_id,
            self::LIFETIME => $this->lifetime_stripe_price_id,
            default => $this->stripe_price_id,
        };
    }

    /**
     * The plan and billing period that a subscription's Stripe prices belong to: current
     * prices first, then earlier ones. Higher plans win when several match.
     *
     * @param  list<string>  $prices
     * @return array{0: self, 1: string}|null
     */
    public static function forPrices(array $prices): ?array
    {
        if ($prices === []) {
            return null;
        }

        $plan = self::query()->where(fn ($q) => $q->whereIn('stripe_price_id', $prices)->orWhereIn('yearly_stripe_price_id', $prices))
            ->orderByDesc('sort')->first();

        if ($plan !== null) {
            return [$plan, in_array($plan->stripe_price_id, $prices, true) ? self::MONTH : self::YEAR];
        }

        $old = DB::table('plan_prices')->join('plans', 'plans.id', '=', 'plan_prices.plan_id')
            ->whereIn('plan_prices.stripe_price_id', $prices)->orderByDesc('plans.sort')
            ->select('plan_prices.plan_id', 'plan_prices.interval')->first();

        return $old === null ? null : [self::query()->findOrFail($old->plan_id), (string) $old->interval];
    }

    public static function free(): self
    {
        return self::query()->where('slug', self::FREE)->firstOrFail();
    }

    /** Keeps a replaced Stripe price mapped to this plan: its existing subscribers stay on it. */
    public function rememberOldPrice(?string $priceId, string $interval = self::MONTH): void
    {
        if ($priceId !== null && $priceId !== '' && $priceId !== $this->stripe_price_id && $priceId !== $this->yearly_stripe_price_id) {
            DB::table('plan_prices')->insertOrIgnore(['plan_id' => $this->id, 'stripe_price_id' => $priceId, 'interval' => $interval, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}

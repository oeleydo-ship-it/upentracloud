<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Subscription;

/**
 * Paying teams and teams in dunning, for the super admin: one row per team, showing its
 * `default` subscription (the newest, if Stripe ever created two).
 */
final class SubscriptionDirectory
{
    public const STATES = ['active', 'past_due', 'canceled', 'dunning'];

    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function list(?string $q, ?string $state): array
    {
        $query = Team::query()
            ->with(['owner', 'subscriptions' => fn ($s) => $s->where('type', 'default')->with('items')->latest('created_at')->latest('id')])
            ->latest('updated_at')->latest('id');

        match ($state) {
            'active' => $query->whereHas('subscriptions', fn ($s) => self::default($s)->whereIn('stripe_status', ['active', 'trialing'])),
            'past_due' => $query->whereHas('subscriptions', fn ($s) => self::default($s)->where('stripe_status', 'past_due')),
            'canceled' => $query->whereHas('subscriptions', fn ($s) => self::default($s)->where('stripe_status', 'canceled')),
            'dunning' => $query->whereNotNull('dunning_step'),
            default => $query->where(fn ($w) => $w->whereHas('subscriptions', fn ($s) => self::default($s))->orWhereNotNull('dunning_step')),
        };

        if ($q !== null) {
            $query->where('name', 'like', Page::like($q));
        }

        $plansBySort = Plan::query()->orderByDesc('sort')->get();
        $planIdByHistoricPrice = DB::table('plan_prices')->pluck('plan_id', 'stripe_price_id');
        $freePlanName = Plan::free()->name;

        return Page::paginate($query, function (Team $team) use ($plansBySort, $planIdByHistoricPrice, $freePlanName): array {
            $subscription = $team->subscriptions->first();
            $planName = $freePlanName;

            if ($subscription instanceof Subscription && $subscription->valid()) {
                $prices = $subscription->items->pluck('stripe_price')->all();
                $matched = $plansBySort->first(fn (Plan $p) => in_array($p->stripe_price_id, $prices, true) || in_array($p->yearly_stripe_price_id, $prices, true));

                if ($matched === null) {
                    $historicPlanIds = collect($prices)->map(fn ($p) => $planIdByHistoricPrice[$p] ?? null)->filter()->all();
                    $matched = $plansBySort->first(fn (Plan $p) => in_array($p->id, $historicPlanIds, true));
                }

                $planName = $matched->name ?? $freePlanName;
            }

            return [
                'team' => ['ulid' => $team->ulid, 'name' => $team->name],
                'owner' => $team->owner->email,
                'plan' => $planName,
                'status' => $subscription instanceof Subscription ? $subscription->stripe_status : null,
                'endsAt' => $subscription instanceof Subscription ? $subscription->ends_at?->toIso8601String() : null,
                'dunning' => $team->dunning_step === null ? null : [
                    'step' => $team->dunning_step,
                    'reason' => $team->dunning_reason,
                    'since' => $team->past_due_since?->toIso8601String(),
                ],
                'stripeUrl' => $team->stripe_id !== null ? 'https://dashboard.stripe.com/customers/'.rawurlencode($team->stripe_id) : null,
                'createdAt' => $subscription instanceof Subscription ? $subscription->created_at?->toIso8601String() : null,
            ];
        });
    }

    /** @return array{active: int, pastDue: int, dunning: int} */
    public function counts(): array
    {
        return [
            'active' => Team::query()->whereHas('subscriptions', fn ($s) => self::default($s)->whereIn('stripe_status', ['active', 'trialing']))->count(),
            'pastDue' => Team::query()->whereHas('subscriptions', fn ($s) => self::default($s)->where('stripe_status', 'past_due'))->count(),
            'dunning' => Team::query()->whereNotNull('dunning_step')->count(),
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $subscriptions
     * @return Builder<TModel>
     */
    private static function default(Builder $subscriptions): Builder
    {
        return $subscriptions->where('type', 'default');
    }
}

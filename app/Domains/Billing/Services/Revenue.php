<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Servers\Models\Server;
use Laravel\Cashier\Subscription;

/**
 * This month's revenue as Upentra records it (spec §9.2). Estimates: Stripe's invoices
 * stay the source of truth (discounts, taxes, proration aren't modelled here).
 */
final class Revenue
{
    /**
     * @return array{subscriptions: string, managed: string, providerCost: string, margin: string, activeSubscriptions: int, managedServers: int}
     */
    public function thisMonth(): array
    {
        $period = now()->format('Y-m');
        $active = Subscription::query()->where('type', 'default')->whereIn('stripe_status', ['active', 'trialing', 'past_due'])->with('items')->get();
        // What each Stripe price brings in a month: yearly prices count for a twelfth.
        $plans = Plan::query()->get();
        $prices = $plans->whereNotNull('stripe_price_id')->pluck('price_monthly', 'stripe_price_id')
            ->union($plans->whereNotNull('yearly_stripe_price_id')->filter(fn (Plan $p) => $p->price_yearly !== null)
                ->mapWithKeys(fn (Plan $p) => [(string) $p->yearly_stripe_price_id => (float) $p->price_yearly / 12]));

        // A subscription on its free trial brings in nothing yet.
        $subscriptions = $active->where('stripe_status', '!=', 'trialing')->sum(fn (Subscription $s) => (float) ($s->items->pluck('stripe_price')->map(fn (mixed $price) => $prices[(string) $price] ?? null)->filter()->first() ?? 0));

        $usage = UsageRecord::withoutTeamScope()->where('kind', UsageRecord::MANAGED_HOUR)->where('period', $period)
            ->groupBy('server_id')->selectRaw('server_id, count(*) as hours, sum(amount) as amount')->get();

        $managed = $usage->sum('amount') / UsageRecord::UNITS_PER_DOLLAR;
        $servers = Server::withoutTeamScope()->withTrashed()->whereIn('id', $usage->pluck('server_id'))->get()->keyBy('id');
        $cost = $usage->sum(function ($row) use ($servers): float {
            $server = $servers->get($row->server_id);

            return $server === null ? 0.0 : min((int) $row->getAttribute('hours') * (float) $server->hourly_cost, (float) $server->monthly_cost);
        });

        return [
            'subscriptions' => self::money($subscriptions),
            'managed' => self::money($managed),
            'providerCost' => self::money($cost),
            'margin' => self::money($managed - $cost),
            'activeSubscriptions' => $active->count(),
            'managedServers' => $usage->count(),
        ];
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}

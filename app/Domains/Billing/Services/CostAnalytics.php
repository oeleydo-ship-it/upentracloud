<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Cost of a team's servers per calendar month (UTC), from stored numbers only:
 * - managed servers: the usage records Upentra bills (actual);
 * - own-provider servers: started hours × hourly list price, capped at the monthly price
 *   (an estimate of the provider's bill, which Upentra doesn't see);
 * - BYO servers: no price, not tracked.
 */
final class CostAnalytics
{
    /**
     * @return array{period: string, isCurrent: bool, servers: list<array<string, mixed>>, totals: array<string, float|null>}
     */
    public function month(Team $team, string $period): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $period, 'UTC') ?: throw new \InvalidArgumentException("Bad period {$period}.");
        $end = $start->addMonth();
        $now = CarbonImmutable::instance(Date::now())->utc();
        $isCurrent = $now->gte($start) && $now->lt($end);
        $until = $isCurrent ? $now : $end;

        $managed = UsageRecord::withoutTeamScope()->where('team_id', $team->id)->where('period', $period)
            ->where('kind', UsageRecord::MANAGED_HOUR)->groupBy('server_id')
            ->selectRaw('server_id, sum(amount) as amount, count(*) as hours')->get()->keyBy('server_id');
        $bandwidth = UsageRecord::withoutTeamScope()->where('team_id', $team->id)->where('period', $period)
            ->where('kind', UsageRecord::BANDWIDTH)->groupBy('server_id')
            ->selectRaw('server_id, sum(quantity) as bytes')->pluck('bytes', 'server_id');

        $rows = [];
        foreach ($this->serversIn($team, $start, $until) as $server) {
            $rows[] = $this->row($server, $start, $end, $until, $isCurrent, $managed->get($server->id), (int) ($bandwidth[$server->id] ?? 0));
        }

        $sum = fn (string $source, string $key) => round(array_sum(array_map(
            fn (array $r) => $r['source'] === $source ? (float) ($r[$key] ?? 0) : 0.0,
            $rows,
        )), 2);
        $plan = TeamPlan::for($team);

        return [
            'period' => $period,
            'isCurrent' => $isCurrent,
            'servers' => $rows,
            'totals' => [
                'billedToDate' => $sum('upentra', 'toDate'),
                'billedProjected' => $sum('upentra', 'projected'),
                'providerToDate' => $sum('provider', 'toDate'),
                'providerProjected' => $sum('provider', 'projected'),
                'plan' => $plan->price_monthly !== null ? (float) $plan->price_monthly : null,
            ],
        ];
    }

    /**
     * Upentra-billed and estimated provider cost for each of the last $months months.
     *
     * @return list<array{period: string, billed: float, provider: float}>
     */
    public function history(Team $team, int $months = 6): array
    {
        $current = CarbonImmutable::instance(Date::now())->utc()->startOfMonth();
        $out = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $period = $current->subMonths($i)->format('Y-m');
            $totals = $this->month($team, $period)['totals'];
            $out[] = ['period' => $period, 'billed' => (float) $totals['billedToDate'], 'provider' => (float) $totals['providerToDate']];
        }

        return $out;
    }

    /** @return list<string> the current month and the 5 before it */
    public static function periods(): array
    {
        $current = CarbonImmutable::instance(Date::now())->utc()->startOfMonth();

        return array_map(fn (int $i) => $current->subMonths($i)->format('Y-m'), range(0, 5));
    }

    /** Started hours between two instants (providers bill each started hour). */
    public static function hours(CarbonInterface $from, CarbonInterface $to): int
    {
        $seconds = $to->getTimestamp() - $from->getTimestamp();

        return $seconds <= 0 ? 0 : (int) ceil($seconds / 3600);
    }

    /** @return Collection<int, Server> servers that existed at some point in [start, until) */
    private function serversIn(Team $team, CarbonInterface $start, CarbonInterface $until): Collection
    {
        return Server::withoutTeamScope()->withTrashed()->where('team_id', $team->id)
            ->where('created_at', '<', $until)
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('deleted_at', '>', $start))
            ->orderBy('name')->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Server $server, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $until, bool $isCurrent, mixed $managed, int $bandwidthBytes): array
    {
        $from = $server->created_at !== null && $server->created_at->gt($start) ? CarbonImmutable::instance($server->created_at) : $start;
        $stop = $server->deleted_at !== null && $server->deleted_at->lt($until) ? CarbonImmutable::instance($server->deleted_at) : $until;
        $hours = self::hours($from, $stop);
        $live = $server->deleted_at === null;
        $remaining = $isCurrent && $live ? self::hours($until, $end) : 0;

        $base = [
            'ulid' => $server->ulid,
            'name' => $server->name,
            'deleted' => ! $live,
            'mode' => $server->mode->value,
            'modeLabel' => $server->mode->label(),
            'provider' => $server->provider_type?->label(),
            'size' => $server->size,
            'region' => $server->region,
            'bandwidthBytes' => $bandwidthBytes,
        ];

        if ($server->mode === ServerMode::Managed) {
            $toDate = $managed !== null ? round((int) $managed->amount / UsageRecord::UNITS_PER_DOLLAR, 2) : 0.0;
            $hourly = $server->hourly_price !== null ? (float) $server->hourly_price : null;
            $cap = $server->monthly_cap !== null ? (float) $server->monthly_cap : null;

            return [...$base,
                'source' => 'upentra',
                'hourly' => $hourly,
                'monthly' => $cap,
                'hours' => $managed !== null ? (int) $managed->hours : 0,
                'toDate' => $toDate,
                'projected' => $hourly !== null ? round(min($cap ?? INF, $toDate + $remaining * $hourly), 2) : $toDate,
            ];
        }

        if ($server->mode === ServerMode::Byo || $server->hourly_cost === null) {
            return [...$base, 'source' => 'untracked', 'hourly' => null, 'monthly' => null, 'hours' => $hours, 'toDate' => null, 'projected' => null];
        }

        $hourly = (float) $server->hourly_cost;
        $monthly = $server->monthly_cost !== null ? (float) $server->monthly_cost : null;
        $cap = $monthly ?? INF;

        return [...$base,
            'source' => 'provider',
            'hourly' => $hourly,
            'monthly' => $monthly,
            'hours' => $hours,
            'toDate' => round(min($cap, $hours * $hourly), 2),
            'projected' => round(min($cap, ($hours + $remaining) * $hourly), 2),
        ];
    }
}

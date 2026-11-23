<?php

declare(strict_types=1);

namespace App\Domains\Billing\Jobs;

use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Hourly (at :05, for the hour just completed): one charge per managed server that existed
 * at the provider during that hour, at its snapshotted hourly price, capped so a server
 * never costs more than its monthly price in a calendar month (UTC). Amounts are in units
 * of $0.00001, the precision of the hourly price, so partial months are charged exactly.
 * Inserts are keyed by server and hour, so re-running is harmless. A scheduled run also
 * fills any of the last 48 hours it missed (a deploy, a scheduler outage), oldest first
 * so the monthly cap is applied in order.
 */
final class AccrueManagedUsage
{
    public const LOOKBACK_HOURS = 48;

    private const ACCRUED_THROUGH = 'billing:accrued-through';

    public function handle(?CarbonInterface $hour = null): void
    {
        if ($hour !== null) {
            $this->accrue($hour);

            return;
        }

        $last = Date::parse(Date::now()->subHour()->format('Y-m-d H:00:00'));
        $from = $last->copy()->subHours(self::LOOKBACK_HOURS - 1);
        $through = Cache::get(self::ACCRUED_THROUGH);
        if (is_string($through) && Date::parse($through)->gte($from)) {
            $from = Date::parse($through)->addHour();
        }

        for ($hour = $from; $hour->lte($last); $hour = $hour->copy()->addHour()) {
            $this->accrue($hour);
            Cache::forever(self::ACCRUED_THROUGH, $hour->toIso8601String());
        }
    }

    private function accrue(CarbonInterface $hour): void
    {
        $start = Date::parse($hour->format('Y-m-d H:00:00'));
        $end = $start->copy()->addHour();
        $period = $start->format('Y-m');

        Server::withoutTeamScope()->withTrashed()
            ->where('mode', ServerMode::Managed)
            ->whereNotNull('provider_server_id')
            ->whereNotNull('hourly_price')
            ->where('created_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('deleted_at', '>', $start))
            ->lazyById()
            ->each(function (Server $server) use ($start, $period): void {
                $cap = (int) round((float) $server->monthly_cap * UsageRecord::UNITS_PER_DOLLAR);
                $used = (int) UsageRecord::withoutTeamScope()
                    ->where('server_id', $server->id)->where('kind', UsageRecord::MANAGED_HOUR)->where('period', $period)
                    ->where('hour_at', '!=', $start)
                    ->sum('amount');
                $amount = min((int) round((float) $server->hourly_price * UsageRecord::UNITS_PER_DOLLAR), $cap - $used);

                if ($amount <= 0) {
                    return;
                }

                UsageRecord::withoutTeamScope()->insertOrIgnore([
                    'ulid' => (string) str()->ulid(),
                    'team_id' => $server->team_id,
                    'server_id' => $server->id,
                    'kind' => UsageRecord::MANAGED_HOUR,
                    'period' => $period,
                    'hour_at' => $start,
                    'quantity' => 1,
                    'amount' => $amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }
}

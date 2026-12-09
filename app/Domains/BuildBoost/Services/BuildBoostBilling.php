<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Turns a finished build machine into one usage record: its minutes, less the plan's free
 * minutes left that month, at the per-minute price it was started at. ReportUsage sends
 * the amount to Stripe's meter like managed-server hours.
 */
final class BuildBoostBilling
{
    public function __construct(
        private readonly BoostEligibility $eligibility,
        private readonly BillingGateway $billing,
    ) {}

    /**
     * Records the machine's usage once. Returns null, only marking it settled, when the
     * outcome isn't charged (it never booted, was lost, or was reaped) or it was already billed.
     */
    public function record(BuildMachine $machine): ?UsageRecord
    {
        return DB::transaction(function () use ($machine): ?UsageRecord {
            /** @var BuildMachine $locked */
            $locked = BuildMachine::withoutTeamScope()->lockForUpdate()->findOrFail($machine->id);
            if ($locked->billed_at !== null) {
                return null;
            }

            $locked->forceFill(['billed_at' => now()])->save();
            $machine->setRawAttributes($locked->getAttributes(), sync: true);

            if ($locked->outcome?->charged() !== true) {
                return null;
            }

            $team = Team::query()->findOrFail($locked->team_id);
            $ended = ($locked->destroyed_at ?? now())->copy()->utc();
            $period = $ended->format('Y-m');
            $minutes = $locked->minutesUsed();
            // A team that can't pay is never billed past its free minutes: the platform absorbs the rest.
            $billable = $this->billing->hasPaymentMethod($team)
                ? max(0, $minutes - $this->eligibility->freeMinutesLeft($team, $period))
                : 0;

            return UsageRecord::withoutTeamScope()->forceCreate([
                'team_id' => $team->id,
                'kind' => UsageRecord::BUILD_BOOST,
                'period' => $period,
                'hour_at' => $ended->startOfHour(),
                'quantity' => $minutes,
                'amount' => $billable * $locked->price_units_per_minute,
            ]);
        });
    }
}

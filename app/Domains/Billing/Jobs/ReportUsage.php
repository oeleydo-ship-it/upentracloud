<?php

declare(strict_types=1);

namespace App\Domains\Billing\Jobs;

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Teams\Models\Team;
use Throwable;

/**
 * Every 15 minutes: sends unreported managed-server and Build boost charges to Stripe's meter. Each is
 * sent with its ULID as the identifier, so Stripe counts it once even if a report is
 * retried; a failure stays unreported and is retried next run. Teams that aren't Stripe
 * customers yet are left until they are.
 */
final class ReportUsage
{
    public function handle(BillingGateway $gateway): void
    {
        UsageRecord::withoutTeamScope()
            ->whereIn('kind', [UsageRecord::MANAGED_HOUR, UsageRecord::BUILD_BOOST])->whereNull('reported_at')->where('amount', '>', 0)
            ->whereIn('team_id', Team::query()->whereNotNull('stripe_id')->select('id'))
            ->lazyById()
            ->each(function (UsageRecord $record) use ($gateway): void {
                $team = Team::query()->find($record->team_id);

                // Without a valid subscription there's no usage item: Stripe would accept the
                // event but never bill it. Keep it until the team subscribes again.
                if ($team === null || $record->hour_at === null || $team->subscription('default')?->valid() !== true) {
                    return;
                }

                try {
                    $gateway->reportUsage($team, $record->amount, $record->ulid, $record->hour_at);
                } catch (Throwable $e) {
                    report($e);

                    return;
                }

                $record->forceFill(['reported_at' => now()])->save();
            });
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Billing\Jobs;

use App\Domains\Billing\Notifications\PlanLimitNearing;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Daily: emails a team's owners when a quota is at 80% or more (plan 2026-11-30). The
 * plan_limit_warnings row (unique per team, resource and month) makes it once a month.
 */
final class WarnNearPlanLimits
{
    public function handle(): void
    {
        $guard = app(PlanLimitGuard::class);
        $period = now()->format('Y-m');

        Team::query()->orderBy('id')->each(function (Team $team) use ($guard, $period): void {
            foreach ($guard->quotas($team) as $resource => $quota) {
                if (! $quota['nearing'] && ! $quota['reached']) {
                    continue;
                }

                $claimed = DB::table('plan_limit_warnings')->insertOrIgnore([
                    'team_id' => $team->id, 'resource' => $resource, 'period' => $period, 'created_at' => now(), 'updated_at' => now(),
                ]);

                if ($claimed === 0) {
                    continue;
                }

                $of = PlanLimitGuard::count((int) $quota['limit'], $resource);
                $summary = "You've used {$quota['used']} of {$of} on the {$quota['plan']} plan.";

                Notification::send(
                    $team->members()->wherePivot('role', TeamRole::Owner->value)->get(),
                    new PlanLimitNearing($team->name, $summary, $quota['reached'], route('teams.billing.show', $team)),
                );
            }
        });
    }
}

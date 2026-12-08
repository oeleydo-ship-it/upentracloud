<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\BuildBoost\Services\BoostEligibility;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;

/** This calendar month's usage for the billing page. */
final class UsageMeter
{
    /**
     * @return array{managed: string, servers: int, apps: int, deploys: int, members: int, bandwidthBytes: int, boost: string, boostMinutes: int, boostFreeLeft: int}
     */
    public function currentMonth(Team $team): array
    {
        $period = now()->format('Y-m');
        $usage = fn (string $kind, string $column) => (int) UsageRecord::withoutTeamScope()
            ->where('team_id', $team->id)->where('period', $period)->where('kind', $kind)->sum($column);

        return [
            'managed' => number_format($usage(UsageRecord::MANAGED_HOUR, 'amount') / UsageRecord::UNITS_PER_DOLLAR, 2, '.', ''),
            'servers' => Server::withoutTeamScope()->where('team_id', $team->id)->where('status', '!=', ServerStatus::Deleted)->count(),
            'apps' => Application::withoutTeamScope()->where('team_id', $team->id)->count(),
            'deploys' => Deployment::withoutTeamScope()->where('team_id', $team->id)
                ->where('status', '!=', DeploymentStatus::Cancelled)->where('created_at', '>=', now()->startOfMonth())->count(),
            'members' => $team->members()->count(),
            'bandwidthBytes' => $usage(UsageRecord::BANDWIDTH, 'quantity'),
            'boost' => number_format($usage(UsageRecord::BUILD_BOOST, 'amount') / UsageRecord::UNITS_PER_DOLLAR, 2, '.', ''),
            'boostMinutes' => $usage(UsageRecord::BUILD_BOOST, 'quantity'),
            'boostFreeLeft' => app(BoostEligibility::class)->freeMinutesLeft($team, $period),
        ];
    }
}

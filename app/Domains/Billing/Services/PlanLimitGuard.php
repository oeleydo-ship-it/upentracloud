<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Models\Plan;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enforces the team's plan limits (spec §9.1). Call it inside the transaction that creates
 * the item: it locks the team row, so two concurrent creates can't both take the last slot.
 * Nothing existing is ever removed when a team is over a limit; only new items are refused.
 */
final class PlanLimitGuard
{
    /**
     * @param  'servers'|'apps'|'deploys'|'members'|'joining'  $resource  `joining`: a member
     *                                                                    accepting an invitation
     * @param  string|null  $invitedEmail  re-inviting this address doesn't take a new slot
     *
     * @throws ValidationException
     */
    public function ensure(Team $team, string $resource, ?string $invitedEmail = null): void
    {
        DB::transaction(function () use ($team, $resource, $invitedEmail): void {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $plan = TeamPlan::for($team);
            $limit = $this->limit($plan, $resource);

            if ($limit === null || $this->used($team, $resource, $invitedEmail) < $limit) {
                return;
            }

            throw ValidationException::withMessages(['plan' => $this->limitMessage($plan, $resource, $limit)]);
        });
    }

    /**
     * @param  'servers'|'apps'|'deploys'|'members'  $resource
     * @return array{plan: string, used: int, limit: int|null, reached: bool, message: string|null}
     */
    public function quota(Team $team, string $resource): array
    {
        $plan = TeamPlan::for($team);
        $limit = $this->limit($plan, $resource);
        $used = $this->used($team, $resource, null);
        $reached = $limit !== null && $used >= $limit;

        return [
            'plan' => $plan->name,
            'used' => $used,
            'limit' => $limit,
            'reached' => $reached,
            'message' => $reached ? $this->limitMessage($plan, $resource, $limit) : null,
        ];
    }

    private function limit(Plan $plan, string $resource): ?int
    {
        return match ($resource) {
            'servers' => $plan->max_servers,
            'apps' => $plan->max_apps,
            'deploys' => $plan->max_deploys_per_month,
            default => $plan->max_members, // members, joining
        };
    }

    private function limitMessage(Plan $plan, string $resource, int $limit): string
    {
        $what = match ($resource) {
            'servers' => $limit === 1 ? '1 server' : "{$limit} servers",
            'apps' => $limit === 1 ? '1 app' : "{$limit} apps",
            'deploys' => "{$limit} deploys a month",
            default => $limit === 1 ? '1 member' : "{$limit} members",
        };

        return "Your {$plan->name} plan includes {$what}. Upgrade to add more.";
    }

    private function used(Team $team, string $resource, ?string $invitedEmail): int
    {
        return match ($resource) {
            'servers' => Server::withoutTeamScope()->where('team_id', $team->id)->where('status', '!=', ServerStatus::Deleted)->count(),
            'apps' => Application::withoutTeamScope()->where('team_id', $team->id)->count(),
            'deploys' => Deployment::withoutTeamScope()->where('team_id', $team->id)
                ->where('status', '!=', DeploymentStatus::Cancelled)
                ->where('created_at', '>=', now()->startOfMonth())->count(),
            'joining' => $team->members()->count(),
            default => $team->members()->count() + TeamInvitation::query()->where('team_id', $team->id)
                ->where('expires_at', '>', now())
                ->when($invitedEmail !== null, fn ($q) => $q->where('email', '!=', $invitedEmail))
                ->count(),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Billing\Models\Plan;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamInvitation;
use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Enforces the team's plan quotas and feature switches (spec §9.1, plan 2026-11-30). Call
 * ensure() inside the transaction that creates the item: it locks the team row, so two
 * concurrent creates can't both take the last slot. Nothing existing is ever removed when a
 * team is over a limit or loses a feature; only new items are refused.
 */
final class PlanLimitGuard
{
    /** Quotas shown to the team, in display order. */
    public const RESOURCES = ['servers', 'apps', 'deploys', 'members', 'databases', 'domains', 'backup_schedules', 'api_tokens'];

    public const FEATURES = ['api_access', 'ip_allowlist', 'hourly_backups'];

    /** Share of a quota at which the team is warned. */
    public const NEARING = 0.8;

    /**
     * @param  string  $resource  one of RESOURCES, or `joining`: a member accepting an invitation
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
     * Runs $create in one transaction after ensure(), so the team lock covers the insert.
     *
     * @template T
     *
     * @param  Closure(): T  $create
     * @return T
     *
     * @throws ValidationException
     */
    public function within(Team $team, string $resource, Closure $create): mixed
    {
        return DB::transaction(function () use ($team, $resource, $create): mixed {
            $this->ensure($team, $resource);

            return $create();
        });
    }

    /**
     * @param  'api_access'|'ip_allowlist'|'hourly_backups'  $feature
     *
     * @throws ValidationException
     */
    public function ensureFeature(Team $team, string $feature, string $field = 'plan'): void
    {
        if (! $this->has(TeamPlan::for($team), $feature)) {
            throw ValidationException::withMessages([$field => self::featureMessage($feature)]);
        }
    }

    /** @return array{apiAccess: bool, ipAllowlist: bool, hourlyBackups: bool} */
    public function features(Team $team): array
    {
        $plan = TeamPlan::for($team);

        return self::planFeatures($plan);
    }

    /** @return array{apiAccess: bool, ipAllowlist: bool, hourlyBackups: bool} */
    public static function planFeatures(Plan $plan): array
    {
        return ['apiAccess' => $plan->api_access, 'ipAllowlist' => $plan->ip_allowlist, 'hourlyBackups' => $plan->hourly_backups];
    }

    /**
     * @return array{plan: string, used: int, limit: int|null, reached: bool, nearing: bool, message: string|null}
     */
    public function quota(Team $team, string $resource): array
    {
        return $this->quotaOn(TeamPlan::for($team), $team, $resource);
    }

    /**
     * Every quota, keyed by resource (one plan lookup).
     *
     * @return array<string, array{plan: string, used: int, limit: int|null, reached: bool, nearing: bool, message: string|null}>
     */
    public function quotas(Team $team): array
    {
        $plan = TeamPlan::for($team);

        return collect(self::RESOURCES)->mapWithKeys(fn (string $r) => [$r => $this->quotaOn($plan, $team, $r)])->all();
    }

    /** The cheapest active plan that has the feature, for upgrade messages. */
    public static function cheapestWith(string $feature): ?Plan
    {
        return Plan::query()->where('is_active', true)->where($feature, true)->orderBy('sort')->first();
    }

    /** "IP allowlists are on the Pro plan and up. Upgrade to use them." */
    public static function featureMessage(string $feature): string
    {
        [$what, $verb] = match ($feature) {
            'api_access' => ['API access is', 'it'],
            'ip_allowlist' => ['IP allowlists are', 'them'],
            'hourly_backups' => ['Hourly backups are', 'them'],
            default => throw new InvalidArgumentException("Unknown plan feature {$feature}."),
        };
        $plan = self::cheapestWith($feature);

        return $plan === null
            ? "{$what} not available on any plan right now."
            : "{$what} on the {$plan->name} plan and up. Upgrade to use {$verb}.";
    }

    /**
     * @return array{plan: string, used: int, limit: int|null, reached: bool, nearing: bool, message: string|null}
     */
    private function quotaOn(Plan $plan, Team $team, string $resource): array
    {
        $limit = $this->limit($plan, $resource);
        $used = $this->used($team, $resource, null);
        $reached = $limit !== null && $used >= $limit;

        return [
            'plan' => $plan->name,
            'used' => $used,
            'limit' => $limit,
            'reached' => $reached,
            'nearing' => ! $reached && $limit !== null && $limit > 0 && $used >= (int) ceil($limit * self::NEARING),
            'message' => $reached ? $this->limitMessage($plan, $resource, $limit) : null,
        ];
    }

    private function has(Plan $plan, string $feature): bool
    {
        return match ($feature) {
            'api_access' => $plan->api_access,
            'ip_allowlist' => $plan->ip_allowlist,
            'hourly_backups' => $plan->hourly_backups,
            default => throw new InvalidArgumentException("Unknown plan feature {$feature}."),
        };
    }

    private function limit(Plan $plan, string $resource): ?int
    {
        return match ($resource) {
            'servers' => $plan->max_servers,
            'apps' => $plan->max_apps,
            'deploys' => $plan->max_deploys_per_month,
            'members', 'joining' => $plan->max_members,
            'databases' => $plan->max_databases,
            'domains' => $plan->max_domains,
            'backup_schedules' => $plan->max_backup_schedules,
            'api_tokens' => $plan->max_api_tokens,
            default => throw new InvalidArgumentException("Unknown plan resource {$resource}."),
        };
    }

    private function limitMessage(Plan $plan, string $resource, int $limit): string
    {
        $what = $resource === 'deploys' ? "{$limit} deploys a month" : self::count($limit, $resource);

        return "Your {$plan->name} plan includes {$what}. Upgrade to add more.";
    }

    /** "1 server", "2 custom domains", "0 API tokens". */
    public static function count(int $n, string $resource): string
    {
        [$one, $many] = match ($resource) {
            'servers' => ['own or connected server', 'own or connected servers'],
            'apps' => ['app', 'apps'],
            'deploys' => ['deploy this month', 'deploys this month'],
            'databases' => ['database', 'databases'],
            'domains' => ['custom domain', 'custom domains'],
            'backup_schedules' => ['backup schedule', 'backup schedules'],
            'api_tokens' => ['API token', 'API tokens'],
            default => ['member', 'members'],
        };

        return $n === 1 ? "1 {$one}" : "{$n} {$many}";
    }

    private function used(Team $team, string $resource, ?string $invitedEmail): int
    {
        return match ($resource) {
            // Managed servers are paid for one by one, so the plan limits only own-provider and BYO servers.
            'servers' => Server::withoutTeamScope()->where('team_id', $team->id)->where('status', '!=', ServerStatus::Deleted)
                ->where('mode', '!=', ServerMode::Managed)->count(),
            'apps' => Application::withoutTeamScope()->where('team_id', $team->id)->count(),
            'deploys' => Deployment::withoutTeamScope()->where('team_id', $team->id)
                ->where('status', '!=', DeploymentStatus::Cancelled)
                ->where('created_at', '>=', now()->startOfMonth())->count(),
            'joining' => $team->members()->count(),
            'members' => $team->members()->count() + TeamInvitation::query()->where('team_id', $team->id)
                ->where('expires_at', '>', now())
                ->when($invitedEmail !== null, fn ($q) => $q->where('email', '!=', $invitedEmail))
                ->count(),
            'databases' => DatabaseInstance::withoutTeamScope()->where('team_id', $team->id)->count(),
            'domains' => Domain::withoutTeamScope()->where('team_id', $team->id)->where('kind', 'custom')->count(),
            'backup_schedules' => BackupSchedule::withoutTeamScope()->where('team_id', $team->id)->count(),
            'api_tokens' => PersonalAccessToken::query()->where('team_id', $team->id)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            default => throw new InvalidArgumentException("Unknown plan resource {$resource}."),
        };
    }
}

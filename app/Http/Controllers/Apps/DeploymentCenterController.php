<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Every deployment of the current team's apps (team scope), with 30-day stats. */
class DeploymentCenterController extends Controller
{
    public const PER_PAGE = 25;

    public const OUTCOMES = ['all', 'succeeded', 'failed', 'cancelled', 'in_progress'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Application::class);

        $filters = $request->validate([
            'outcome' => ['nullable', Rule::in(self::OUTCOMES)],
            'app' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $outcome = $filters['outcome'] ?? 'all';
        $search = trim((string) ($filters['q'] ?? ''));

        $page = Deployment::query()
            ->with(['application.server', 'triggeredBy'])
            ->when($outcome !== 'all', fn (Builder $q) => self::outcome($q, $outcome))
            ->when(($filters['app'] ?? null) !== null, fn (Builder $q) => $q->whereHas('application', fn (Builder $a) => $a->where('ulid', $filters['app'])))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('commit_message', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('commit_sha', 'like', addcslashes($search, '%_\\').'%')
                ->orWhere('branch', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();

        return Inertia::render('deployments/index', [
            'deployments' => [
                'data' => collect($page->items())->map(fn (Deployment $d) => self::present($d))->values()->all(),
                'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
            ],
            'stats' => self::stats(),
            'apps' => Application::query()->orderBy('name')->get(['ulid', 'name'])
                ->map(fn (Application $a) => ['ulid' => $a->ulid, 'name' => $a->name])->values()->all(),
            'filters' => ['outcome' => $outcome, 'app' => $filters['app'] ?? null, 'q' => $search],
            'canDeploy' => $team !== null && $user->hasPermission($team, Permission::Deploy),
        ]);
    }

    /** @param  Builder<Deployment>  $query */
    private static function outcome(Builder $query, string $outcome): void
    {
        match ($outcome) {
            'succeeded' => $query->where('status', DeploymentStatus::Completed),
            'failed' => $query->where('status', DeploymentStatus::Failed),
            'cancelled' => $query->where('status', DeploymentStatus::Cancelled),
            default => $query->whereNotIn('status', [DeploymentStatus::Completed, DeploymentStatus::Failed, DeploymentStatus::Cancelled]),
        };
    }

    /**
     * Last 30 days. Durations are finished_at − started_at of completed deployments.
     *
     * @return array<string, mixed>
     */
    public static function stats(): array
    {
        $now = Date::now();
        $rows = Deployment::query()->where('created_at', '>=', $now->copy()->subDays(30))
            ->get(['status', 'created_at', 'started_at', 'finished_at']);

        $count = fn (DeploymentStatus $s) => $rows->filter(fn (Deployment $d) => $d->status === $s)->count();
        $succeeded = $count(DeploymentStatus::Completed);
        $failed = $count(DeploymentStatus::Failed);
        $durations = $rows->filter(fn (Deployment $d) => $d->status === DeploymentStatus::Completed && $d->started_at !== null && $d->finished_at !== null)
            ->map(fn (Deployment $d) => max(0, (int) $d->started_at?->diffInSeconds($d->finished_at, true)))
            ->values();

        $days = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i)->toDateString();
            $days[$day] = ['date' => $day, 'succeeded' => 0, 'failed' => 0, 'other' => 0];
        }
        foreach ($rows as $d) {
            $day = $d->created_at?->toDateString();
            if ($day === null || ! isset($days[$day])) {
                continue;
            }
            $key = match ($d->status) {
                DeploymentStatus::Completed => 'succeeded',
                DeploymentStatus::Failed => 'failed',
                default => 'other',
            };
            $days[$day][$key]++;
        }

        return [
            'total' => $rows->count(),
            'succeeded' => $succeeded,
            'failed' => $failed,
            'cancelled' => $count(DeploymentStatus::Cancelled),
            'inProgress' => Deployment::query()->whereNotIn('status', [DeploymentStatus::Completed, DeploymentStatus::Failed, DeploymentStatus::Cancelled])->count(),
            // Success rate over deployments that reached an outcome (cancelled ones excluded).
            'successRate' => $succeeded + $failed > 0 ? round($succeeded / ($succeeded + $failed) * 100, 1) : null,
            'avgDurationSeconds' => $durations->isNotEmpty() ? (int) round((float) $durations->avg()) : null,
            'maxDurationSeconds' => $durations->isNotEmpty() ? (int) $durations->max() : null,
            'daily' => array_values($days),
        ];
    }

    /** @return array<string, mixed> */
    public static function present(Deployment $d): array
    {
        $app = $d->application;
        $end = $d->finished_at ?? ($d->started_at !== null ? Date::now() : null);

        return [
            'ulid' => $d->ulid,
            'status' => $d->status->value,
            'statusLabel' => $d->status->label(),
            'trigger' => $d->trigger,
            'branch' => $d->branch,
            'commitSha' => $d->commit_sha,
            'commitMessage' => $d->commit_message,
            'failureReason' => $d->failure_reason,
            'triggeredBy' => $d->triggeredBy?->name,
            'isRollback' => $d->rollback_of !== null,
            'createdAt' => $d->created_at?->toIso8601String(),
            'startedAt' => $d->started_at?->toIso8601String(),
            'finishedAt' => $d->finished_at?->toIso8601String(),
            'durationSeconds' => $d->started_at !== null && $end instanceof CarbonInterface ? max(0, (int) $d->started_at->diffInSeconds($end, true)) : null,
            'cancelRequested' => $d->cancel_requested_at !== null,
            'canCancel' => $d->status->isCancellable() && $d->cancel_requested_at === null,
            'app' => ['ulid' => $app->ulid, 'name' => $app->name, 'server' => $app->server->name],
        ];
    }
}

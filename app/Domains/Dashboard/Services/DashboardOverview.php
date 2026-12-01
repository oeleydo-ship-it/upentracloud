<?php

declare(strict_types=1);

namespace App\Domains\Dashboard\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerEvent;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Everything the project dashboard shows apart from the utilization charts: summary cards,
 * infrastructure health, the unified resource list and the activity feed. Every number is
 * read from the database; team scoping comes from BelongsToTeam on the models.
 *
 * Apps have no stored run state, so it is derived: running = latest deployment completed on
 * a ready server and not in maintenance; deploying = latest deployment in progress;
 * failed = latest deployment failed; stopped = everything else (never deployed, cancelled,
 * maintenance mode, server not ready). A database counts as healthy when its server is ready.
 */
final class DashboardOverview
{
    /** Usage at or above this percentage marks a server as under pressure. */
    public const PRESSURE_PERCENT = 90;

    /** A ready server whose agent has been silent for this long is reported. */
    public const AGENT_SILENT_MINUTES = 10;

    /** @var Collection<int, Server>|null */
    private ?Collection $servers = null;

    /** @var Collection<int, Application>|null */
    private ?Collection $apps = null;

    /** @var Collection<int, DatabaseInstance>|null */
    private ?Collection $databases = null;

    /** @var array<int, DeploymentStatus>|null application id => latest deployment status */
    private ?array $latestStatus = null;

    /**
     * @return array<string, array<string, int>>
     */
    public function summary(): array
    {
        $servers = $this->servers();
        $apps = $this->apps()->map(fn (Application $a) => $this->appState($a));
        $databases = $this->databases();
        $healthyDatabases = $databases->filter(fn (DatabaseInstance $d) => $d->server?->status === ServerStatus::Ready)->count();

        $monthStart = Date::now()->startOfMonth();
        $month = Deployment::query()->where('created_at', '>=', $monthStart)->get(['status']);

        return [
            'servers' => [
                'total' => $servers->count(),
                'online' => $servers->where('status', ServerStatus::Ready)->count(),
                'offline' => $servers->where('status', ServerStatus::Offline)->count(),
                'other' => $servers->whereNotIn('status', [ServerStatus::Ready, ServerStatus::Offline])->count(),
            ],
            'applications' => [
                'total' => $apps->count(),
                'running' => $apps->filter(fn (string $s) => $s === 'running')->count(),
                'deploying' => $apps->filter(fn (string $s) => $s === 'deploying')->count(),
                'failed' => $apps->filter(fn (string $s) => $s === 'failed')->count(),
                'stopped' => $apps->filter(fn (string $s) => $s === 'stopped')->count(),
            ],
            'databases' => [
                'total' => $databases->count(),
                'healthy' => $healthyDatabases,
                'unhealthy' => $databases->count() - $healthyDatabases,
            ],
            'deployments' => [
                'thisMonth' => $month->count(),
                'succeeded' => $month->where('status', DeploymentStatus::Completed)->count(),
                'failed' => $month->where('status', DeploymentStatus::Failed)->count(),
            ],
        ];
    }

    /**
     * Overall state plus the reasons for it, most severe first.
     *
     * @return array{status: string, issues: list<array{severity: string, message: string, href: string|null}>}
     */
    public function health(): array
    {
        $servers = $this->servers();
        if ($servers->isEmpty()) {
            return ['status' => 'empty', 'issues' => []];
        }

        $issues = [];
        $silentSince = Date::now()->subMinutes(self::AGENT_SILENT_MINUTES);

        foreach ($servers as $server) {
            $href = "/servers/{$server->ulid}";

            if (in_array($server->status, [ServerStatus::Offline, ServerStatus::Failed], true)) {
                $issues[] = ['severity' => 'critical', 'message' => "{$server->name} is {$server->status->label()}.", 'href' => $href];

                continue;
            }

            if ($server->status !== ServerStatus::Ready) {
                continue;
            }

            $metric = $server->latestMetric;
            if ($metric === null) {
                continue;
            }

            if ($metric->recorded_at->lt($silentSince)) {
                $issues[] = ['severity' => 'warning', 'message' => "{$server->name}: no metrics since {$metric->recorded_at->diffForHumans()}.", 'href' => $href];

                continue;
            }

            $usage = [
                'CPU' => (float) $metric->cpu_percent,
                'Memory' => $metric->memory_total_mb > 0 ? $metric->memory_used_mb / $metric->memory_total_mb * 100 : 0.0,
                'Disk' => (float) $metric->disk_total_gb > 0 ? (float) $metric->disk_used_gb / (float) $metric->disk_total_gb * 100 : 0.0,
            ];

            foreach ($usage as $label => $percent) {
                if ($percent >= self::PRESSURE_PERCENT) {
                    $issues[] = ['severity' => 'warning', 'message' => sprintf('%s: %s at %d%%.', $server->name, $label, (int) round($percent)), 'href' => $href];
                }
            }
        }

        foreach ($this->apps() as $app) {
            if ($this->appState($app) === 'failed') {
                $issues[] = ['severity' => 'warning', 'message' => "{$app->name}: last deployment failed.", 'href' => "/apps/{$app->ulid}"];
            }
        }

        usort($issues, fn (array $a, array $b) => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));

        $status = match (true) {
            collect($issues)->contains('severity', 'critical') => 'critical',
            $issues !== [] => 'degraded',
            default => 'healthy',
        };

        return ['status' => $status, 'issues' => $issues];
    }

    /**
     * Servers, apps and databases as one list. `state` is running|stopped|failed|pending and
     * drives the dashboard's status filters.
     *
     * @return list<array<string, mixed>>
     */
    public function resources(): array
    {
        $rows = [];

        foreach ($this->servers() as $server) {
            $metric = $server->latestMetric;
            $rows[] = [
                'id' => "server:{$server->ulid}",
                'kind' => 'server',
                'ulid' => $server->ulid,
                'name' => $server->name,
                'href' => "/servers/{$server->ulid}",
                'state' => match ($server->status) {
                    ServerStatus::Ready => 'running',
                    ServerStatus::Offline, ServerStatus::Suspended => 'stopped',
                    ServerStatus::Failed => 'failed',
                    default => 'pending',
                },
                'statusLabel' => $server->status->label(),
                'subtitle' => implode(' · ', array_filter([$server->provider_type?->label() ?? $server->mode->label(), $server->region !== null ? strtoupper($server->region) : null, $server->size])),
                'ip' => $server->ipv4,
                'cpuPercent' => $metric !== null ? round((float) $metric->cpu_percent, 1) : null,
                'memoryPercent' => $metric !== null && $metric->memory_total_mb > 0 ? round($metric->memory_used_mb / $metric->memory_total_mb * 100, 1) : null,
                'createdAt' => $server->created_at?->toIso8601String(),
            ];
        }

        foreach ($this->apps() as $app) {
            $state = $this->appState($app);
            $rows[] = [
                'id' => "app:{$app->ulid}",
                'kind' => 'app',
                'ulid' => $app->ulid,
                'name' => $app->name,
                'href' => "/apps/{$app->ulid}",
                'state' => $state === 'deploying' ? 'pending' : $state,
                'statusLabel' => match ($state) {
                    'running' => $app->maintenance_mode ? 'Maintenance' : 'Running',
                    'deploying' => 'Deploying',
                    'failed' => 'Deploy failed',
                    default => match (true) {
                        $app->maintenance_mode => 'Maintenance',
                        isset($this->latestStatus()[$app->id]) => 'Stopped',
                        default => 'Not deployed',
                    },
                },
                'subtitle' => implode(' · ', [($app->detected_type ?? $app->type)->label(), $app->server->name]),
                'ip' => null,
                'cpuPercent' => null,
                'memoryPercent' => null,
                'createdAt' => $app->created_at?->toIso8601String(),
            ];
        }

        foreach ($this->databases() as $database) {
            $ready = $database->server?->status === ServerStatus::Ready;
            $rows[] = [
                'id' => "database:{$database->ulid}",
                'kind' => 'database',
                'ulid' => $database->ulid,
                'name' => $database->name,
                'href' => $database->server !== null ? "/servers/{$database->server->ulid}?tab=databases" : '/databases',
                'state' => $ready ? 'running' : 'stopped',
                'statusLabel' => $ready ? 'Available' : 'Server not ready',
                'subtitle' => implode(' · ', array_filter([$database->engine->label(), $database->server?->name])),
                'ip' => null,
                'cpuPercent' => null,
                'memoryPercent' => null,
                'createdAt' => $database->created_at?->toIso8601String(),
            ];
        }

        return $rows;
    }

    /**
     * Audit entries, deployments and server status changes merged, newest first.
     *
     * @return list<array{id: string, kind: string, title: string, detail: string|null, tone: string, at: string, href: string|null}>
     */
    public function activity(?Team $team, int $limit = 15): array
    {
        $items = collect();

        if ($team !== null) {
            AuditLog::query()->where('team_id', $team->id)->with('user')->latest('id')->limit($limit)->get()
                ->each(fn (AuditLog $log) => $items->push([
                    'id' => "audit:{$log->id}",
                    'kind' => 'audit',
                    'title' => ucfirst(str_replace(['.', '_'], ' ', $log->action)),
                    'detail' => 'by '.($log->user !== null ? $log->user->name : 'System'),
                    'tone' => 'neutral',
                    'at' => $log->created_at,
                    'href' => null,
                ]));
        }

        Deployment::query()->with('application')->latest('id')->limit($limit)->get()
            ->each(fn (Deployment $d) => $items->push([
                'id' => "deployment:{$d->ulid}",
                'kind' => 'deployment',
                'title' => "Deployment {$d->status->label()}: {$d->application->name}",
                'detail' => $d->branch.($d->commit_sha !== null ? ' · '.substr($d->commit_sha, 0, 7) : ''),
                'tone' => match ($d->status) {
                    DeploymentStatus::Completed => 'success',
                    DeploymentStatus::Failed => 'danger',
                    DeploymentStatus::Cancelled => 'neutral',
                    default => 'info',
                },
                'at' => $d->finished_at ?? $d->created_at ?? Date::now(),
                'href' => "/apps/{$d->application->ulid}/deployments/{$d->ulid}",
            ]));

        $servers = $this->servers()->keyBy('id');
        if ($servers->isNotEmpty()) {
            ServerEvent::query()->whereIn('server_id', $servers->keys())->latest('id')->limit($limit)->get()
                ->each(function (ServerEvent $e) use ($items, $servers): void {
                    /** @var Server $server */
                    $server = $servers->get($e->server_id);
                    $to = ServerStatus::tryFrom($e->to_status);
                    $items->push([
                        'id' => "server-event:{$e->id}",
                        'kind' => 'server',
                        'title' => "{$server->name} is now ".($to?->label() ?? $e->to_status),
                        'detail' => $e->message,
                        'tone' => match ($to) {
                            ServerStatus::Ready => 'success',
                            ServerStatus::Offline, ServerStatus::Failed => 'danger',
                            default => 'info',
                        },
                        'at' => $e->created_at,
                        'href' => "/servers/{$server->ulid}",
                    ]);
                });
        }

        return $items
            ->sortByDesc(fn (array $item) => $item['at']->getTimestamp())
            ->take($limit)
            ->map(fn (array $item) => [...$item, 'at' => Carbon::instance($item['at'])->toIso8601String()])
            ->values()
            ->all();
    }

    /** running|deploying|failed|stopped, see the class comment. */
    public function appState(Application $app): string
    {
        $status = $this->latestStatus()[$app->id] ?? null;

        return match (true) {
            $status === DeploymentStatus::Failed => 'failed',
            $status !== null && ! $status->isFinished() => 'deploying',
            $status === DeploymentStatus::Completed && ! $app->maintenance_mode && $app->server->status === ServerStatus::Ready => 'running',
            default => 'stopped',
        };
    }

    /** @return Collection<int, Server> */
    public function servers(): Collection
    {
        return $this->servers ??= Server::query()->with('latestMetric')->latest('id')->get();
    }

    /** @return Collection<int, Application> */
    public function apps(): Collection
    {
        return $this->apps ??= Application::query()->with('server')->latest('id')->get();
    }

    /** @return Collection<int, DatabaseInstance> */
    private function databases(): Collection
    {
        return $this->databases ??= DatabaseInstance::query()->with('server')->latest('id')->get();
    }

    /** @return array<int, DeploymentStatus> */
    private function latestStatus(): array
    {
        if ($this->latestStatus !== null) {
            return $this->latestStatus;
        }

        $ids = $this->apps()->pluck('id');
        if ($ids->isEmpty()) {
            return $this->latestStatus = [];
        }

        $latestIds = Deployment::query()->whereIn('application_id', $ids)
            ->selectRaw('max(id) as id')->groupBy('application_id')->pluck('id');

        return $this->latestStatus = Deployment::query()->whereIn('id', $latestIds)->get(['application_id', 'status'])
            ->mapWithKeys(fn (Deployment $d) => [$d->application_id => $d->status])
            ->all();
    }
}

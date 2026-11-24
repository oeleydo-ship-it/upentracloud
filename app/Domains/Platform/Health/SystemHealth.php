<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health;

use App\Domains\Deployments\Models\Deployment;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * The admin overview: every dependency checked on its own, so one that's down doesn't take
 * the page with it, plus queue sizes, recent failed jobs and platform counts.
 */
final class SystemHealth
{
    public const TAG = 'health.checks';

    /** Queues Horizon works, by connection (config/horizon.php). */
    private const QUEUES = [
        'redis' => ['default', 'metrics', 'billing', 'notifications'],
        'redis-long' => ['provisioning', 'ssh', 'deployments'],
    ];

    public function __construct(private readonly Container $container) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        return [
            'checks' => $this->checks(),
            'queues' => $this->queues(),
            'servers' => $this->servers(),
            'recentFailedJobs' => $this->recentFailedJobs(),
            'platform' => [
                'users' => User::query()->count(),
                'teams' => Team::query()->count(),
                'deploymentsToday' => Deployment::withoutTeamScope()->where('created_at', '>=', now()->startOfDay())->count(),
            ],
        ];
    }

    /** @return list<array{name: string, status: string, summary: string}> */
    private function checks(): array
    {
        $rows = [];

        /** @var HealthCheck $check */
        foreach ($this->container->tagged(self::TAG) as $check) {
            try {
                $result = $check->run();
            } catch (Throwable $e) {
                // Never the message: it can carry a DSN or a password.
                $result = CheckResult::down('Check failed: '.class_basename($e));
            }

            $rows[] = ['name' => $check->name(), 'status' => $result->status, 'summary' => $result->summary];
        }

        return $rows;
    }

    /** @return list<array{name: string, size: int|null}> */
    private function queues(): array
    {
        $rows = [];

        foreach (self::QUEUES as $connection => $queues) {
            foreach ($queues as $queue) {
                try {
                    $size = Queue::connection($connection)->size($queue);
                } catch (Throwable) {
                    $size = null;
                }

                $rows[] = ['name' => $queue, 'size' => $size];
            }
        }

        return $rows;
    }

    /** @return array{ready: int, offline: int, failed: int, suspended: int} */
    private function servers(): array
    {
        $counts = Server::withoutTeamScope()
            ->whereIn('status', [ServerStatus::Ready, ServerStatus::Offline, ServerStatus::Failed, ServerStatus::Suspended])
            ->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return [
            'ready' => (int) ($counts[ServerStatus::Ready->value] ?? 0),
            'offline' => (int) ($counts[ServerStatus::Offline->value] ?? 0),
            'failed' => (int) ($counts[ServerStatus::Failed->value] ?? 0),
            'suspended' => (int) ($counts[ServerStatus::Suspended->value] ?? 0),
        ];
    }

    /** @return list<array{uuid: string, queue: string, job: string, error: string, failedAt: string}> */
    private function recentFailedJobs(): array
    {
        try {
            $jobs = DB::table('failed_jobs')->orderByDesc('failed_at')->orderByDesc('id')->limit(10)
                ->get(['uuid', 'queue', 'payload', 'exception', 'failed_at']);
        } catch (Throwable) {
            return [];
        }

        return array_values($jobs->map(function (object $job): array {
            $payload = json_decode((string) $job->payload, true);
            $name = is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'Unknown job';

            return [
                'uuid' => (string) $job->uuid,
                'queue' => (string) $job->queue,
                'job' => class_basename($name),
                'error' => Str::limit(strtok((string) $job->exception, "\n") ?: '', 200),
                'failedAt' => now()->parse((string) $job->failed_at)->toIso8601String(),
            ];
        })->all());
    }
}

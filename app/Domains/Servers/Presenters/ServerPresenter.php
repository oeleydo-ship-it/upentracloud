<?php

declare(strict_types=1);

namespace App\Domains\Servers\Presenters;

use App\Domains\Applications\Models\Application;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Servers\Services\PhpVersionManager;

/**
 * Shapes servers for Inertia pages. Only public fields: never keys, tokens,
 * hashes or provider credentials.
 */
final class ServerPresenter
{
    private const STEP_LABELS = [
        'create-provider-server' => 'Create server at provider',
        'wait-for-server-active' => 'Wait for the server to start',
        'wait-for-ssh' => 'Connect over SSH',
        'run-provisioning-script' => 'Install the stack',
        'install-agent' => 'Install the metrics agent',
        'mark-server-ready' => 'Ready',
    ];

    public function __construct(private readonly ProvisioningPipeline $pipeline) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Server $server): array
    {
        $lastSnapshot = $server->relationLoaded('latestSnapshot')
            ? $server->latestSnapshot
            : ServerSnapshot::query()->where('server_id', $server->id)->latest('id')->first();

        $appsCount = $server->getAttribute('applications_count')
            ?? Application::query()->where('server_id', $server->id)->count();
        $databasesCount = $server->getAttribute('databases_count')
            ?? DatabaseInstance::query()->where('server_id', $server->id)->count();
        $hasBackupSchedule = $server->getAttribute('backup_schedules_count') !== null
            ? (int) $server->getAttribute('backup_schedules_count') > 0
            : BackupSchedule::query()->where('server_id', $server->id)->exists();

        return [
            'ulid' => $server->ulid,
            'name' => $server->name,
            'status' => $server->status->value,
            'statusLabel' => $server->status === ServerStatus::Ready && $server->ssh_unreachable_since !== null
                ? 'SSH unreachable'
                : $server->status->label(),
            'sshUnreachable' => $server->ssh_unreachable_since === null ? null : [
                'since' => $server->ssh_unreachable_since->toIso8601String(),
                'reason' => $server->ssh_unreachable_reason,
            ],
            'statusStepText' => $this->statusStepText($server),
            'mode' => $server->mode->value,
            'modeLabel' => $server->mode->label(),
            'provider' => $server->provider_type?->label(),
            'region' => $server->region,
            'size' => $server->size,
            'tags' => $server->tags ?? [],
            'ipv4' => $server->ipv4,
            'monthlyCost' => $server->monthly_cost,
            'appsCount' => (int) $appsCount,
            'databasesCount' => (int) $databasesCount,
            'provisionedAt' => $server->provisioned_at?->toIso8601String(),
            'lastBackupAt' => $lastSnapshot?->created_at?->toIso8601String(),
            'hasBackupSchedule' => $hasBackupSchedule,
            'latestMetric' => $this->latestMetric($server),
            'createdAt' => $server->created_at?->toIso8601String(),
        ];
    }

    private function statusStepText(Server $server): ?string
    {
        return match ($server->status) {
            ServerStatus::Deleting => 'Detaching volumes & tearing down…',
            ServerStatus::Creating => 'Creating server at provider…',
            ServerStatus::WaitingForIp => 'Waiting for public IP…',
            ServerStatus::Connecting => 'Connecting over SSH…',
            ServerStatus::Provisioning => $this->isInstallingAgent($server) ? 'Installing metrics agent…' : 'Installing server stack…',
            ServerStatus::Failed => $server->failure_reason ?: 'Setup interrupted — check details',
            ServerStatus::Offline => $server->unreachable_since !== null
                ? 'Not responding — reconnecting automatically'
                : 'Powered off',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Server $server): array
    {
        return [
            ...$this->summary($server),
            'ipv6' => $server->ipv6,
            'sshPort' => $server->ssh_port,
            'sshdPorts' => $server->sshd_ports,
            'failedStep' => $server->failed_step,
            'failureReason' => $server->failure_reason,
            'provisionedAt' => $server->provisioned_at?->toIso8601String(),
            'lastSeenAt' => $server->last_seen_at?->toIso8601String(),
            'hourlyCost' => $server->hourly_cost,
            'monthlyCost' => $server->monthly_cost,
            'publicKey' => $server->sshKey?->public_key,
            'phpInventory' => $server->php_inventory ?? [],
            'phpInventoryAt' => $server->php_inventory_at?->toIso8601String(),
            'supportedPhpVersions' => PhpVersionManager::SUPPORTED,
            // Monthly managed servers: their price, and whether the first payment is still due.
            'billedMonthly' => $server->billedMonthly(),
            'priceMonthly' => $server->billedMonthly() ? $server->monthly_cap : null,
            'awaitingPayment' => $server->awaitingPayment(),
        ];
    }

    /**
     * @return list<array{key: string, label: string, state: string}>
     */
    public function steps(Server $server): array
    {
        $steps = $this->pipeline->stepsFor($server);
        $current = $this->currentStep($server, $steps);

        return array_map(function (string $step, int $index) use ($server, $current): array {
            $state = match (true) {
                $server->status === ServerStatus::Ready, in_array($server->status, [ServerStatus::Offline, ServerStatus::Suspended], true) => 'done',
                $server->status === ServerStatus::Failed && $step === $server->failed_step => 'failed',
                $current === null => 'pending',
                $index < $current => 'done',
                $index === $current => $server->status === ServerStatus::Failed ? 'failed' : 'running',
                default => 'pending',
            };

            return ['key' => $step, 'label' => self::STEP_LABELS[$step] ?? $step, 'state' => $state];
        }, $steps, array_keys($steps));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tasks(Server $server): array
    {
        return $server->tasks()->latest('id')->limit(5)->get()
            ->map(fn (ServerTask $task) => [
                'ulid' => $task->ulid,
                'name' => $task->name,
                'status' => $task->status->value,
                'exitCode' => $task->exit_code,
                'output' => $task->output,
                'startedAt' => $task->started_at?->toIso8601String(),
                'finishedAt' => $task->finished_at?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestMetric(Server $server): ?array
    {
        $metric = $server->latestMetric;

        return $metric === null ? null : [
            'recordedAt' => $metric->recorded_at->toIso8601String(),
            'cpuPercent' => (float) $metric->cpu_percent,
            'load1' => (float) $metric->load1,
            'memoryUsedMb' => $metric->memory_used_mb,
            'memoryTotalMb' => $metric->memory_total_mb,
            'diskUsedGb' => (float) $metric->disk_used_gb,
            'diskTotalGb' => (float) $metric->disk_total_gb,
        ];
    }

    /**
     * Index of the step being worked on, or null before anything started.
     *
     * @param  list<string>  $steps
     */
    private function currentStep(Server $server, array $steps): ?int
    {
        if ($server->status === ServerStatus::Failed) {
            $index = array_search($server->failed_step, $steps, true);

            return $index === false ? null : $index;
        }

        $key = match ($server->status) {
            ServerStatus::Creating => 'create-provider-server',
            ServerStatus::WaitingForIp => 'wait-for-server-active',
            ServerStatus::Connecting => 'wait-for-ssh',
            ServerStatus::Provisioning => $this->isInstallingAgent($server) ? 'install-agent' : 'run-provisioning-script',
            default => null,
        };

        $index = $key === null ? false : array_search($key, $steps, true);

        return $index === false ? null : $index;
    }

    private function isInstallingAgent(Server $server): bool
    {
        return $server->tasks()->latest('id')->value('name') === 'Install metrics agent';
    }
}

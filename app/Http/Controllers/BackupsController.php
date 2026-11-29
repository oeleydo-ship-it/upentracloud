<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Backups\Jobs\RestoreBackupJob;
use App\Domains\Backups\Jobs\RunBackupJob;
use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class BackupsController extends Controller
{
    public function index(PlanLimitGuard $limits): Response
    {
        Gate::authorize('viewAny', Server::class);

        $destinations = BackupDestination::query()
            ->latest('id')
            ->get()
            ->map(fn (BackupDestination $d): array => [
                'ulid' => $d->ulid,
                'name' => $d->name,
                'driver' => $d->driver,
                'bucket' => $d->bucket,
                'region' => $d->region,
                'endpoint' => $d->endpoint,
            ])
            ->values()
            ->all();

        $schedules = BackupSchedule::query()
            ->with(['destination', 'server', 'database'])
            ->latest('id')
            ->get()
            ->map(fn (BackupSchedule $s): array => [
                'ulid' => $s->ulid,
                'destinationName' => $s->destination->name,
                'serverName' => $s->server->name,
                'databaseName' => $s->database?->name,
                'frequency' => $s->frequency,
                'retentionDays' => $s->retention_days,
                'isActive' => $s->is_active,
                'lastRunAt' => $s->last_run_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $backups = Backup::query()
            ->with(['destination', 'server', 'database'])
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (Backup $b): array => [
                'ulid' => $b->ulid,
                'status' => $b->status,
                'destinationName' => $b->destination->name,
                'serverName' => $b->server->name,
                'databaseName' => $b->database?->name,
                'storagePath' => $b->storage_path,
                'sizeBytes' => $b->size_bytes,
                'createdAt' => $b->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        $snapshots = ServerSnapshot::query()
            ->with('server')
            ->latest('id')
            ->get()
            ->map(fn (ServerSnapshot $sn): array => [
                'ulid' => $sn->ulid,
                'name' => $sn->name,
                'status' => $sn->status,
                'serverUlid' => $sn->server->ulid,
                'serverName' => $sn->server->name,
                'provider' => $sn->server->provider_type?->label() ?? 'Custom Server',
                'createdAt' => $sn->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        $servers = Server::query()
            ->where('status', ServerStatus::Ready)
            ->orderBy('name')
            ->get(['id', 'ulid', 'name', 'mode', 'provider_type', 'ipv4'])
            ->map(fn (Server $s): array => [
                'ulid' => $s->ulid,
                'name' => $s->name,
                'mode' => $s->mode->value,
                'provider' => $s->provider_type?->label() ?? 'Custom Server',
                'ipv4' => $s->ipv4,
            ])
            ->values()
            ->all();

        $databases = DatabaseInstance::query()->orderBy('name')->get(['id', 'ulid', 'name'])
            ->map(fn (DatabaseInstance $db): array => ['ulid' => $db->ulid, 'name' => $db->name])->values()->all();

        return Inertia::render('backups/index', [
            'destinations' => $destinations,
            'schedules' => $schedules,
            'backups' => $backups,
            'snapshots' => $snapshots,
            'servers' => $servers,
            'databases' => $databases,
            'backupRules' => $this->rules($limits),
        ]);
    }

    /**
     * What the current team's plan allows for new schedules. Existing schedules outside
     * these rules (after a downgrade) keep running.
     *
     * @return array{maxRetentionDays: int|null, hourly: bool, hourlyMessage: string|null, quota: array<string, mixed>}|null
     */
    private function rules(PlanLimitGuard $limits): ?array
    {
        $team = app(CurrentTeam::class)->get();

        if ($team === null) {
            return null;
        }

        $hourly = $limits->features($team)['hourlyBackups'];

        return [
            'maxRetentionDays' => TeamPlan::for($team)->max_backup_retention_days,
            'hourly' => $hourly,
            'hourlyMessage' => $hourly ? null : PlanLimitGuard::featureMessage('hourly_backups'),
            'quota' => $limits->quota($team, 'backup_schedules'),
        ];
    }

    /**
     * Takes a full server OS snapshot via DigitalOcean/Hetzner API, or creates an OS & app
     * archive snapshot on custom/BYO servers over SSH.
     */
    public function storeSnapshot(Request $request, ProviderManager $providers, SshService $ssh, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $data = $request->validate([
            'server_ulid' => ['required', 'string'],
            'name' => ['required', 'string', 'max:120'],
        ]);

        $server = Server::query()->where('ulid', $data['server_ulid'])->firstOrFail();
        Gate::authorize('manage', $server);

        if ($server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['server_ulid' => "Server {$server->name} must be ready before taking an OS backup."]);
        }

        $name = trim($data['name']);

        if ($server->mode !== ServerMode::Byo && $server->provider_server_id !== null && $server->providerAccount !== null) {
            try {
                $providers->for($server->providerAccount)->snapshot($server->provider_server_id, $name);
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['name' => "Provider snapshot failed: {$e->getMessage()}"]);
            }
        } else {
            $safe = preg_replace('/[^a-zA-Z0-9._-]/', '-', $name) ?: 'snapshot';
            $archive = Shell::quote("/var/backups/upentra/{$safe}.tar.gz");
            $cmd = "mkdir -p /var/backups/upentra && tar -czf {$archive} /etc/nginx /etc/ssh /home/upentra/apps 2>/dev/null || true";
            try {
                $ssh->execute($server, $cmd, timeout: 120);
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['name' => "Custom server backup failed: {$e->getMessage()}"]);
            }
        }

        $snapshot = ServerSnapshot::query()->create([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'name' => $name,
            'status' => 'completed',
        ]);

        $providerLabel = $server->provider_type?->label() ?? 'Custom SSH';
        $audit->record('server.snapshot_created', $server, ['snapshot' => $name, 'provider' => $providerLabel]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$providerLabel} OS snapshot '{$snapshot->name}' initiated for {$server->name}."]);

        return back();
    }

    public function destroySnapshot(ServerSnapshot $snapshot, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $name = $snapshot->name;
        $snapshot->delete();
        $audit->record('server.snapshot_deleted', null, ['snapshot' => $name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Snapshot {$name} removed."]);

        return back();
    }

    public function storeDestination(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', Rule::in(['s3', 'r2', 'b2', 'custom'])],
            'bucket' => ['required', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:64'],
            'endpoint' => ['nullable', 'url', 'max:255'],
            'access_key' => ['required', 'string', 'max:255'],
            'secret_key' => ['required', 'string', 'max:255'],
        ]);

        $destination = BackupDestination::query()->create([
            'name' => $data['name'],
            'driver' => $data['driver'],
            'bucket' => $data['bucket'],
            'region' => $data['region'] ?? null,
            'endpoint' => $data['endpoint'] ?? null,
            'credentials' => [
                'access_key' => $data['access_key'],
                'secret_key' => $data['secret_key'],
            ],
        ]);

        $audit->record('backup.destination_created', $destination, ['name' => $destination->name, 'driver' => $destination->driver]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Destination {$destination->name} added."]);

        return back();
    }

    public function destroyDestination(BackupDestination $destination, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $name = $destination->name;
        $destination->delete();
        $audit->record('backup.destination_deleted', null, ['name' => $name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Destination {$name} removed."]);

        return back();
    }

    public function storeSchedule(Request $request, AuditLogger $audit, PlanLimitGuard $limits): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $data = $request->validate([
            'destination_ulid' => ['required', 'string'],
            'server_ulid' => ['required', 'string'],
            'database_ulid' => ['nullable', 'string'],
            'frequency' => ['required', Rule::in(['hourly', 'daily', 'weekly'])],
            'retention_days' => ['required', 'integer', Rule::in([7, 14, 30, 90])],
        ]);

        $destination = BackupDestination::query()->where('ulid', $data['destination_ulid'])->firstOrFail();
        $server = Server::query()->where('ulid', $data['server_ulid'])->firstOrFail();
        $database = isset($data['database_ulid']) && $data['database_ulid'] !== ''
            ? DatabaseInstance::query()->where('ulid', $data['database_ulid'])->firstOrFail()
            : null;

        $team = Team::query()->findOrFail($server->team_id);
        $maxRetention = TeamPlan::for($team)->max_backup_retention_days;

        if ($maxRetention !== null && (int) $data['retention_days'] > $maxRetention) {
            $plan = TeamPlan::for($team)->name;

            throw ValidationException::withMessages(['retention_days' => "Your {$plan} plan keeps backups up to {$maxRetention} days. Upgrade to keep them longer."]);
        }

        if ($data['frequency'] === 'hourly') {
            $limits->ensureFeature($team, 'hourly_backups', 'frequency');
        }

        $schedule = $limits->within($team, 'backup_schedules', function () use ($destination, $server, $database, $data): BackupSchedule {
            return BackupSchedule::query()->create([
                'backup_destination_id' => $destination->id,
                'server_id' => $server->id,
                'database_instance_id' => $database?->id,
                'frequency' => $data['frequency'],
                'retention_days' => (int) $data['retention_days'],
                'is_active' => true,
            ]);
        });

        $audit->record('backup.schedule_created', $schedule, ['frequency' => $schedule->frequency]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup schedule created.']);

        return back();
    }

    public function destroySchedule(BackupSchedule $schedule, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $schedule->delete();
        $audit->record('backup.schedule_deleted', null, ['ulid' => $schedule->ulid]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup schedule removed.']);

        return back();
    }

    public function trigger(BackupSchedule $schedule, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $backup = Backup::query()->create([
            'backup_schedule_id' => $schedule->id,
            'backup_destination_id' => $schedule->backup_destination_id,
            'server_id' => $schedule->server_id,
            'database_instance_id' => $schedule->database_instance_id,
            'status' => 'pending',
        ]);

        $schedule->forceFill(['last_run_at' => now()])->save();
        RunBackupJob::dispatch($backup->id);

        $audit->record('backup.triggered', $backup);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup queued.']);

        return back();
    }

    public function restore(Backup $backup, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);
        abort_unless($backup->status === 'completed', 422, 'Only completed backups can be restored.');

        RestoreBackupJob::dispatch($backup->id);
        $audit->record('backup.restore_triggered', $backup);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup restore queued.']);

        return back();
    }
}

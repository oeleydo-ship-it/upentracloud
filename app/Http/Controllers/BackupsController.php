<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Backups\Exceptions\StorageException;
use App\Domains\Backups\Jobs\RestoreBackupJob;
use App\Domains\Backups\Jobs\RunBackupJob;
use App\Domains\Backups\Jobs\RunScheduledBackups;
use App\Domains\Backups\Models\Backup;
use App\Domains\Backups\Models\BackupDestination;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Backups\Services\BackupRestorer;
use App\Domains\Backups\Services\EndpointGuard;
use App\Domains\Backups\Services\S3Client;
use App\Domains\Backups\Services\S3Location;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Actions\RestoreServerSnapshot;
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
                'encrypt' => $s->encrypt,
                'kind' => $s->database_instance_id !== null ? 'database' : 'files',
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
                'kind' => $b->kind,
                'encrypted' => $b->encrypted,
                'checksum' => $b->checksum_sha256,
                'verifiedAt' => $b->verified_at?->toIso8601String(),
                'failureReason' => $b->failure_reason,
                'finishedAt' => $b->finished_at?->toIso8601String(),
                'restoreStatus' => $b->restore_status,
                'restoreMessage' => $b->restore_message,
                'canRestore' => BackupRestorer::canRestore($b) && ! in_array($b->restore_status, ['queued', 'running'], true),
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
                'replacesDisk' => RestoreServerSnapshot::replacesDisk($sn->server),
                'canRestore' => $sn->status === 'completed' && $sn->server->status === ServerStatus::Ready && RestoreServerSnapshot::supports($sn->server),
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

        $databases = DatabaseInstance::query()->with('server')->orderBy('name')->get()
            ->map(fn (DatabaseInstance $db): array => ['ulid' => $db->ulid, 'name' => $db->name, 'serverUlid' => $db->server?->ulid])->values()->all();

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
            $archive = Shell::quote((new ServerSnapshot(['name' => $name]))->archivePath());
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

    /** Puts the snapshot's server back to it. The server's name must be typed to confirm. */
    public function restoreSnapshot(Request $request, ServerSnapshot $snapshot, RestoreServerSnapshot $restore): RedirectResponse
    {
        Gate::authorize('manage', $snapshot->server);

        $restore->handle($snapshot, (string) $request->string('confirm'));
        Inertia::flash('toast', ['type' => 'success', 'message' => "Restoring {$snapshot->server->name} from {$snapshot->name}."]);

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

    public function storeDestination(Request $request, AuditLogger $audit, S3Client $storage, EndpointGuard $guard): RedirectResponse
    {
        Gate::authorize('create', Server::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', Rule::in(['s3', 'r2', 'b2', 'wasabi', 'custom'])],
            'bucket' => ['required', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/i'],
            'endpoint' => ['nullable', 'url', 'max:255'],
            'access_key' => ['required', 'string', 'max:255'],
            'secret_key' => ['required', 'string', 'max:255'],
        ]);

        $endpoint = isset($data['endpoint']) && $data['endpoint'] !== '' ? rtrim((string) $data['endpoint'], '/') : null;
        if ($data['driver'] === 'wasabi') {
            $data['region'] ??= 'us-east-1';
            $endpoint ??= S3Location::wasabiEndpoint($data['region']);
        }
        $needsEndpoint = in_array($data['driver'], ['r2', 'custom'], true)
            || ($data['driver'] === 'b2' && ($data['region'] ?? null) === null);
        if ($needsEndpoint && $endpoint === null) {
            throw ValidationException::withMessages(['endpoint' => 'This storage provider needs its S3 endpoint URL.']);
        }
        if ($endpoint !== null && ($problem = $guard->problem($endpoint)) !== null) {
            throw ValidationException::withMessages(['endpoint' => $problem]);
        }

        $destination = new BackupDestination([
            'name' => $data['name'],
            'driver' => $data['driver'],
            'bucket' => $data['bucket'],
            'region' => $data['region'] ?? null,
            'endpoint' => $endpoint,
            'credentials' => [
                'access_key' => $data['access_key'],
                'secret_key' => $data['secret_key'],
            ],
        ]);

        // Prove the credentials can write and delete before saving them.
        $probe = 'upentra-check/'.$destination->ulid.'.txt';
        try {
            $storage->put($destination, $probe, 'Upentra checks it can write here. Safe to delete.');
            $storage->delete($destination, $probe);
        } catch (StorageException $e) {
            throw ValidationException::withMessages(['access_key' => "Couldn't write to the bucket: {$e->getMessage()}"]);
        }

        $destination->save();
        $destination->encryptionKey();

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
            'encrypt' => ['sometimes', 'boolean'],
        ]);

        $destination = BackupDestination::query()->where('ulid', $data['destination_ulid'])->firstOrFail();
        $server = Server::query()->where('ulid', $data['server_ulid'])->firstOrFail();
        $database = isset($data['database_ulid']) && $data['database_ulid'] !== ''
            ? DatabaseInstance::query()->where('ulid', $data['database_ulid'])->firstOrFail()
            : null;

        Gate::authorize('manage', $server);
        if ($database !== null && $database->server_id !== $server->id) {
            throw ValidationException::withMessages(['database_ulid' => "That database is not on {$server->name}."]);
        }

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
                'encrypt' => (bool) ($data['encrypt'] ?? true),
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

        if (Backup::query()->where('backup_schedule_id', $schedule->id)->whereIn('status', ['pending', 'running'])->exists()) {
            throw ValidationException::withMessages(['schedule' => 'A backup for this schedule is already running.']);
        }

        $backup = RunScheduledBackups::fromSchedule($schedule);

        $schedule->forceFill(['last_run_at' => now()])->save();
        RunBackupJob::dispatch($backup->id);

        $audit->record('backup.triggered', $backup);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup queued.']);

        return back();
    }

    public function restore(Backup $backup, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('create', Server::class);
        Gate::authorize('manage', $backup->server);

        if (! BackupRestorer::canRestore($backup)) {
            throw ValidationException::withMessages(['backup' => 'Only verified backups can be restored.']);
        }
        if (in_array($backup->restore_status, ['queued', 'running'], true)) {
            throw ValidationException::withMessages(['backup' => 'This backup is already being restored.']);
        }

        $backup->forceFill(['restore_status' => 'queued', 'restore_message' => null])->save();
        RestoreBackupJob::dispatch($backup->id);
        $audit->record('backup.restore_triggered', $backup);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup restore queued.']);

        return back();
    }
}

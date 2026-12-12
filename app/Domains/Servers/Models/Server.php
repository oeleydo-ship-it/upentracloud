<?php

declare(strict_types=1);

namespace App\Domains\Servers\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Backups\Models\BackupSchedule;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Scheduling\Models\Worker;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Events\LiveUpdate;
use App\Domains\Servers\Events\ServerStatusChanged;
use App\Domains\Servers\Exceptions\StaleServerState;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $provider_account_id
 * @property ServerMode $mode
 * @property ProviderType|null $provider_type
 * @property string|null $provider_server_id
 * @property string $name
 * @property string|null $region
 * @property string|null $size
 * @property list<string>|null $tags
 * @property ServerStatus $status
 * @property string|null $ipv4
 * @property string|null $ipv6
 * @property int $ssh_port
 * @property list<int>|null $sshd_ports the ports sshd listens on, as the agent last reported them
 * @property string|null $host_key_fingerprint
 * @property string|null $agent_token_hash
 * @property string|null $byo_token_hash
 * @property Carbon|null $byo_token_expires_at
 * @property string|null $failed_step
 * @property string|null $failure_reason
 * @property string|null $hourly_cost
 * @property string|null $monthly_cost
 * @property string|null $hourly_price customer price of a managed server (snapshot)
 * @property string|null $monthly_cap customer monthly cap of a managed server (snapshot); the monthly price of a monthly one
 * @property int|null $managed_plan_id set on managed servers billed monthly (their own Stripe subscription)
 * @property Carbon|null $payment_pending_at set while a monthly managed server waits for its first payment
 * @property Carbon|null $provisioned_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $unreachable_since
 * @property Carbon|null $ssh_unreachable_since set while the SSH port fails CheckSshPort (the server itself may be up)
 * @property string|null $ssh_unreachable_reason
 * @property Carbon|null $postgres_installed_at
 * @property Carbon|null $docker_installed_at when Docker Engine was found or installed (shows Docker in the sidebar)
 * @property array<string, string>|null $service_status
 * @property Carbon|null $crontab_out_of_sync_at
 * @property Carbon|null $workers_out_of_sync_at
 * @property Carbon|null $created_at
 * @property string|null $os_name
 * @property string|null $kernel
 * @property int|null $cpu_cores
 * @property list<array{mount: string, totalGb: float, usedGb: float}>|null $disk_partitions
 * @property-read SshKey|null $sshKey
 * @property-read ProviderAccount|null $providerAccount
 * @property-read ServerMetric|null $latestMetric
 */
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid, SoftDeletes;

    protected $fillable = [
        'team_id', 'provider_account_id', 'mode', 'provider_type', 'provider_server_id', 'name',
        'region', 'size', 'tags', 'status', 'ipv4', 'ipv6', 'ssh_port', 'hourly_cost', 'monthly_cost', 'hourly_price', 'monthly_cap',
        'managed_plan_id', 'payment_pending_at', 'os_version', 'arch',
    ];

    protected $hidden = ['agent_token_hash', 'byo_token_hash', 'host_key_fingerprint'];

    /** @var array<string, mixed> */
    protected $attributes = ['ssh_port' => 22];

    protected function casts(): array
    {
        return [
            'mode' => ServerMode::class,
            'provider_type' => ProviderType::class,
            'status' => ServerStatus::class,
            'byo_token_expires_at' => 'datetime',
            'provisioned_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'unreachable_since' => 'datetime',
            'ssh_unreachable_since' => 'datetime',
            'postgres_installed_at' => 'datetime',
            'docker_installed_at' => 'datetime',
            'service_status' => 'array',
            'php_inventory' => 'array',
            'php_inventory_at' => 'datetime',
            'disk_partitions' => 'array',
            'sshd_ports' => 'array',
            'tags' => 'array',
            'crontab_out_of_sync_at' => 'datetime',
            'workers_out_of_sync_at' => 'datetime',
            'hourly_cost' => 'decimal:5',
            'monthly_cost' => 'decimal:2',
            'hourly_price' => 'decimal:5',
            'monthly_cap' => 'decimal:2',
            'payment_pending_at' => 'datetime',
        ];
    }

    /** The Cashier subscription type of a monthly managed server. */
    public function subscriptionType(): string
    {
        return 'server_'.$this->ulid;
    }

    /** Billed monthly on its own subscription (managed servers from 2026-12-04 on). */
    public function billedMonthly(): bool
    {
        return $this->managed_plan_id !== null;
    }

    public function awaitingPayment(): bool
    {
        return $this->payment_pending_at !== null;
    }

    /**
     * Move to a new status, recording the change and announcing it to the browser.
     * Compare-and-set: the row must still hold the status this model last saw, so a
     * stale model (a long-running step, a concurrent request) can never overwrite a newer status.
     *
     * @throws InvalidArgumentException when the lifecycle does not allow the move
     * @throws StaleServerState when another process changed the status first
     */
    public function transitionTo(ServerStatus $to, ?string $message = null): void
    {
        $from = $this->status;

        if (! $from->canTransitionTo($to)) {
            throw new InvalidArgumentException("A server can't go from {$from->value} to {$to->value}.");
        }

        DB::transaction(function () use ($from, $to, $message): void {
            $updated = static::withoutTeamScope()->withTrashed()
                ->whereKey($this->getKey())
                ->where('status', $from->value)
                ->update(['status' => $to->value, 'updated_at' => now()]);

            if ($updated !== 1) {
                throw new StaleServerState;
            }

            $this->forceFill(['status' => $to])->syncOriginalAttribute('status');

            ServerEvent::query()->create([
                'server_id' => $this->id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'message' => $message,
            ]);
        });

        LiveUpdate::send(new ServerStatusChanged($this->ulid, $to->value, $this->failed_step));
    }

    /**
     * @return HasOne<SshKey, $this>
     */
    public function sshKey(): HasOne
    {
        return $this->hasOne(SshKey::class);
    }

    /**
     * @return HasMany<ServerEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ServerEvent::class);
    }

    /**
     * @return HasMany<ServerTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(ServerTask::class);
    }

    /**
     * @return HasOne<ServerMetric, $this>
     */
    public function latestMetric(): HasOne
    {
        return $this->hasOne(ServerMetric::class)->latestOfMany('recorded_at');
    }

    /**
     * @return HasMany<DatabaseInstance, $this>
     */
    public function databases(): HasMany
    {
        return $this->hasMany(DatabaseInstance::class);
    }

    /**
     * @return HasMany<DatabaseUser, $this>
     */
    public function databaseUsers(): HasMany
    {
        return $this->hasMany(DatabaseUser::class);
    }

    /**
     * @return HasMany<CronJob, $this>
     */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class);
    }

    /**
     * @return HasMany<Worker, $this>
     */
    public function workers(): HasMany
    {
        return $this->hasMany(Worker::class);
    }

    /**
     * @return HasMany<ServerSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(ServerSnapshot::class);
    }

    /**
     * @return HasOne<ServerSnapshot, $this>
     */
    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(ServerSnapshot::class)->latestOfMany('id');
    }

    /**
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /**
     * @return HasMany<BackupSchedule, $this>
     */
    public function backupSchedules(): HasMany
    {
        return $this->hasMany(BackupSchedule::class);
    }

    /**
     * @return BelongsTo<ProviderAccount, $this>
     */
    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(ProviderAccount::class);
    }

    protected static function newFactory(): ServerFactory
    {
        return ServerFactory::new();
    }
}

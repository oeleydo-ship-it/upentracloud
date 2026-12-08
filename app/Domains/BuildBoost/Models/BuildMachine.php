<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Models;

use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\BuildBoost\Enums\BuildMachineStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One temporary machine a boosted deployment built on, from creation until it was deleted.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int|null $deployment_id
 * @property ProviderType $provider_type
 * @property int|null $provider_account_id
 * @property string|null $provider_server_id
 * @property string $region
 * @property BoostSize $size
 * @property BuildMachineStatus $status
 * @property BuildMachineOutcome|null $outcome
 * @property string|null $ipv4
 * @property string|null $private_key
 * @property string|null $host_key_fingerprint
 * @property int $price_units_per_minute units of $0.00001
 * @property string|null $artifact_key
 * @property Carbon|null $ready_at
 * @property Carbon|null $destroyed_at
 * @property Carbon|null $billed_at
 * @property bool $reaped
 * @property Carbon $created_at
 */
class BuildMachine extends Model
{
    use BelongsToTeam, HasPublicUlid;

    /** Billed machine time per build never exceeds this. */
    public const MAX_MINUTES = 45;

    protected $fillable = [
        'team_id', 'deployment_id', 'provider_type', 'provider_account_id', 'provider_server_id', 'region', 'size',
        'status', 'outcome', 'ipv4', 'private_key', 'host_key_fingerprint', 'price_units_per_minute', 'artifact_key',
        'ready_at', 'destroyed_at', 'billed_at', 'reaped',
    ];

    protected $hidden = ['private_key'];

    protected function casts(): array
    {
        return [
            'provider_type' => ProviderType::class,
            'size' => BoostSize::class,
            'status' => BuildMachineStatus::class,
            'outcome' => BuildMachineOutcome::class,
            'private_key' => 'encrypted',
            'price_units_per_minute' => 'integer',
            'ready_at' => 'datetime',
            'destroyed_at' => 'datetime',
            'billed_at' => 'datetime',
            'reaped' => 'boolean',
        ];
    }

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<ProviderAccount, $this> */
    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(ProviderAccount::class)->withoutGlobalScopes();
    }

    /** @param  Builder<self>  $query */
    public function scopeLive(Builder $query): void
    {
        $query->where('status', '!=', BuildMachineStatus::Destroyed);
    }

    /** Whole minutes from creation to deletion (or now), at least 1 and at most MAX_MINUTES. */
    public function minutesUsed(): int
    {
        $seconds = max(0, $this->created_at->diffInSeconds($this->destroyed_at ?? now(), absolute: true));

        return min(self::MAX_MINUTES, max(1, (int) ceil($seconds / 60)));
    }
}

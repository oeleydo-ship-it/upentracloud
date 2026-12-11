<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Exceptions\StaleDeploymentState;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Models\User;
use Database\Factories\DeploymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $application_id
 * @property DeploymentStatus $status
 * @property string $trigger
 * @property string|null $commit_sha
 * @property string|null $commit_message
 * @property string $branch
 * @property int|null $triggered_by
 * @property int|null $rollback_of
 * @property string|null $release_path
 * @property string|null $color
 * @property BoostSize|null $build_boost the Build boost machine size this deploy builds on
 * @property string|null $failure_reason
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property-read Application $application
 * @property Carbon|null $cancel_requested_at
 * @property int|null $cancelled_by
 * @property-read User|null $triggeredBy
 */
class Deployment extends Model
{
    /** @use HasFactory<DeploymentFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid;

    protected $fillable = [
        'team_id', 'application_id', 'status', 'trigger', 'commit_sha', 'commit_message', 'branch',
        'triggered_by', 'rollback_of', 'release_path', 'color', 'build_boost',
    ];

    protected function casts(): array
    {
        return [
            'template_release' => 'encrypted:array',
            'status' => DeploymentStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'build_boost' => BoostSize::class,
        ];
    }

    /**
     * Compare-and-set status change (a cancelled or finished deployment can't be revived).
     *
     * @throws InvalidArgumentException when the move isn't allowed
     * @throws StaleDeploymentState when another process changed the status first
     */
    public function transitionTo(DeploymentStatus $to): void
    {
        $from = $this->status;

        if (! $from->canTransitionTo($to)) {
            throw new InvalidArgumentException("A deployment can't go from {$from->value} to {$to->value}.");
        }

        $values = ['status' => $to->value, 'updated_at' => now()];

        if ($to->isFinished()) {
            $values['finished_at'] = now();
        } elseif ($from === DeploymentStatus::Queued) {
            $values['started_at'] = now();
        }

        $updated = static::withoutTeamScope()->whereKey($this->getKey())->where('status', $from->value)->update($values);

        if ($updated !== 1) {
            throw new StaleDeploymentState;
        }

        $this->forceFill($values)->syncOriginal();
        $this->status = $to;
        $this->syncOriginalAttribute('status');
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /**
     * @return HasMany<DeploymentStage, $this>
     */
    public function stages(): HasMany
    {
        return $this->hasMany(DeploymentStage::class)->orderBy('id');
    }

    /**
     * The build machine this deploy built on, when it was boosted.
     *
     * @return HasOne<BuildMachine, $this>
     */
    public function buildMachine(): HasOne
    {
        return $this->hasOne(BuildMachine::class)->withoutGlobalScopes()->latest('id');
    }

    protected static function newFactory(): DeploymentFactory
    {
        return DeploymentFactory::new();
    }
}

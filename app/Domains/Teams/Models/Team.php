<?php

declare(strict_types=1);

namespace App\Domains\Teams\Models;

use App\Domains\Billing\Models\Plan;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Models\User;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Billable;

/**
 * @property int $id
 * @property string $ulid
 * @property int $owner_id
 * @property string $name
 * @property bool $personal_team
 * @property bool $require_two_factor members must use 2FA or a passkey
 * @property bool $web_terminal_enabled members may open terminals and consoles in the browser
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $stripe_id
 * @property Carbon|null $past_due_since
 * @property Carbon|null $suspended_at
 * @property string|null $dunning_step grace|suspended|deleted
 * @property string|null $dunning_reason payment|no_subscription
 * @property int|null $lifetime_plan_id the plan bought once, kept for good
 * @property Carbon|null $lifetime_purchased_at
 * @property Carbon|null $trial_ends_at end of a trial without a card (Cashier's generic trial)
 * @property int|null $trial_plan_id the plan of a running trial without a card
 * @property Carbon|null $trial_used_at when the team started its one free trial, either kind
 * @property Carbon|null $trial_reminded_at when owners were told the trial ends soon
 * @property Carbon|null $trial_ended_at when a trial ended without becoming a subscription
 * @property-read User $owner
 */
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use Billable, HasFactory, HasPublicUlid;

    protected $fillable = ['name', 'owner_id', 'personal_team'];

    protected function casts(): array
    {
        return [
            'personal_team' => 'boolean',
            'require_two_factor' => 'boolean',
            'web_terminal_enabled' => 'boolean',
            'trial_ends_at' => 'datetime',
            'past_due_since' => 'datetime',
            'suspended_at' => 'datetime',
            'lifetime_purchased_at' => 'datetime',
            'trial_used_at' => 'datetime',
            'trial_reminded_at' => 'datetime',
            'trial_ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function lifetimePlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'lifetime_plan_id');
    }

    /** @return BelongsTo<Plan, $this> */
    public function trialPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'trial_plan_id');
    }

    /** Stripe receipts and invoices go to the team owner. */
    public function stripeEmail(): ?string
    {
        return $this->owner()->value('email');
    }

    public function stripeName(): ?string
    {
        return $this->name;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsToMany<User, $this, TeamMember, 'membership'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_members')
            ->using(TeamMember::class)
            ->as('membership')
            ->withPivot(['role', 'permissions', 'restrict_to_assigned_sites'])
            ->withTimestamps();
    }

    /**
     * Used by the scoped `teams/{team}/ip-restrictions/{ipRestriction}` binding.
     *
     * @return HasMany<IpRestriction, $this>
     */
    public function ipRestrictions(): HasMany
    {
        return $this->hasMany(IpRestriction::class);
    }

    protected static function newFactory(): TeamFactory
    {
        return TeamFactory::new();
    }
}

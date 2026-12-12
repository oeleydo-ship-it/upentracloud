<?php

namespace App\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Contracts\TeamRepository;
use App\Domains\Teams\Enums\Permission;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Models\TeamMember;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $github_id GitHub account used for "Continue with GitHub"
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property array<string, string>|null $brand_theme Own panel colours (see BrandTheme), or null for the platform default
 * @property string|null $remember_token
 * @property int|null $current_team_id
 * @property bool $is_super_admin
 * @property Carbon|null $trial_used_at when a team they owned started its free trial
 * @property Carbon|null $suspended_at
 * @property string|null $suspension_reason
 * @property-read Team|null $currentTeam
 * @property-read TeamMember $membership Pivot, present when loaded through Team::members()
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'brand_theme'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUlid, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_super_admin' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_super_admin' => 'boolean',
            'suspended_at' => 'datetime',
            'trial_used_at' => 'datetime',
            'brand_theme' => 'array',
        ];
    }

    /** Suspended by a super admin: can't sign in or use API tokens. */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** Signs in with more than a password: confirmed two-factor codes or a passkey. */
    public function hasSecondFactor(): bool
    {
        return $this->hasEnabledTwoFactorAuthentication() || $this->passkeys()->exists();
    }

    /**
     * @return BelongsToMany<Team, $this, TeamMember, 'membership'>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_members')
            ->using(TeamMember::class)
            ->as('membership')
            ->withPivot(['role', 'permissions', 'restrict_to_assigned_sites'])
            ->withTimestamps();
    }

    /**
     * Sites explicitly assigned to this user across teams.
     *
     * @return BelongsToMany<Application, $this>
     */
    public function assignedApplications(): BelongsToMany
    {
        return $this->belongsToMany(Application::class, 'team_member_applications', 'user_id', 'application_id')
            ->withPivot('team_id')
            ->withTimestamps();
    }

    /**
     * @return HasMany<Team, $this>
     */
    public function ownedTeams(): HasMany
    {
        return $this->hasMany(Team::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function currentTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'current_team_id');
    }

    public function personalTeam(): Team
    {
        return app(TeamRepository::class)->personalTeamOf($this);
    }

    public function membershipOn(?Team $team): ?TeamMember
    {
        if ($team === null) {
            return null;
        }

        $membership = $this->teams()->whereKey($team->getKey())->first()?->membership;

        return $membership instanceof TeamMember ? $membership : null;
    }

    public function roleOn(?Team $team): ?TeamRole
    {
        $role = $this->membershipOn($team)?->getAttribute('role');

        return $role instanceof TeamRole ? $role : null;
    }

    /**
     * Effective permissions for this user on the given team (role defaults or per-member override).
     *
     * @return list<Permission>
     */
    public function effectivePermissions(Team $team): array
    {
        $membership = $this->membershipOn($team);
        if ($membership === null) {
            return [];
        }

        $role = $membership->role;
        if ($role === TeamRole::Owner) {
            return Permission::cases();
        }

        $custom = $membership->permissions;
        if (is_array($custom)) {
            $resolved = [];
            foreach ($custom as $value) {
                if (! is_string($value)) {
                    continue;
                }
                $perm = Permission::tryFrom($value);
                if ($perm !== null) {
                    $resolved[$perm->value] = $perm;
                }
            }

            return array_values($resolved);
        }

        return $role->permissions();
    }

    public function hasPermission(Team $team, Permission $permission): bool
    {
        return in_array($permission, $this->effectivePermissions($team), true);
    }

    public function isRestrictedToAssignedSites(?Team $team): bool
    {
        if ($team === null) {
            return false;
        }

        $membership = $this->membershipOn($team);
        if ($membership === null || $membership->role === TeamRole::Owner) {
            return false;
        }

        return (bool) $membership->restrict_to_assigned_sites;
    }

    /**
     * Application IDs explicitly assigned to this user within the given team.
     *
     * @return list<int>
     */
    public function assignedApplicationIds(Team $team): array
    {
        return array_map(
            'intval',
            DB::table('team_member_applications')
                ->where('team_id', $team->id)
                ->where('user_id', $this->id)
                ->pluck('application_id')
                ->all(),
        );
    }

    public function canAccessApplication(Application $app): bool
    {
        $team = Team::query()->whereKey($app->team_id)->first();
        if ($team === null || ! $this->belongsToTeam($team)) {
            return false;
        }

        if (! $this->isRestrictedToAssignedSites($team)) {
            return true;
        }

        return in_array($app->id, $this->assignedApplicationIds($team), true);
    }

    public function belongsToTeam(Team $team): bool
    {
        return $this->teams()->whereKey($team->getKey())->exists();
    }
}

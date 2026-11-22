<?php

declare(strict_types=1);

namespace App\Domains\Applications\Models;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Models\Domain;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Database\Factories\ApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $server_id
 * @property string $name
 * @property string $slug
 * @property AppType $type
 * @property AppType|null $detected_type
 * @property string|null $repository_url
 * @property string $source git|template
 * @property string $repository_provider
 * @property string|null $repository_full_name
 * @property string $branch
 * @property bool $auto_deploy
 * @property string $webhook_secret
 * @property string $deploy_key_public
 * @property string $deploy_key_private
 * @property int|null $github_deploy_key_id
 * @property int|null $github_hook_id
 * @property int|null $port_blue
 * @property int|null $port_green
 * @property string|null $active_color
 * @property string|null $web_directory
 * @property string $health_check_path
 * @property string|null $deploy_script
 * @property Carbon|null $created_at
 * @property-read Server $server
 */
class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid, SoftDeletes;

    public const BASE_PATH = '/home/upentra/apps';

    protected $fillable = [
        'team_id', 'server_id', 'name', 'slug', 'type', 'source', 'detected_type', 'repository_url', 'repository_provider',
        'repository_full_name', 'branch', 'auto_deploy', 'port_blue', 'port_green', 'web_directory', 'health_check_path',
    ];

    protected $hidden = ['webhook_secret', 'deploy_key_private', 'live_slug'];

    protected function casts(): array
    {
        return [
            'type' => AppType::class,
            'detected_type' => AppType::class,
            'auto_deploy' => 'boolean',
            'webhook_secret' => 'encrypted',
            'deploy_key_private' => 'encrypted',
        ];
    }

    /** Installed from a marketplace template rather than deployed from Git. */
    public function isTemplate(): bool
    {
        return $this->source === 'template';
    }

    /**
     * Docker Compose project name. Git apps run as {slug}-blue / {slug}-green, marketplace
     * apps as {slug}-app; the suffixes never coincide, so no app can share (and wipe)
     * another app's project or volumes, whatever slugs customers pick.
     */
    public function composeProject(?string $color = null): string
    {
        return $this->isTemplate() ? "{$this->slug}-app" : "{$this->slug}-".($color ?? 'blue');
    }

    /** @return HasOne<TemplateInstall, $this> */
    public function templateInstall(): HasOne
    {
        return $this->hasOne(TemplateInstall::class)->withoutGlobalScopes();
    }

    /** The type deploys use: the chosen one, or what detection found for "auto". */
    public function effectiveType(): ?AppType
    {
        return $this->type === AppType::Auto ? $this->detected_type : $this->type;
    }

    public function path(): string
    {
        return self::BASE_PATH.'/'.$this->slug;
    }

    public function production(): Environment
    {
        return $this->environments()->firstOrCreate(['name' => 'production']);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class)->withoutGlobalScopes();
    }

    /**
     * @return HasMany<Environment, $this>
     */
    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->withoutGlobalScopes();
    }

    /**
     * @return HasMany<Domain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class)->withoutGlobalScopes();
    }

    protected static function newFactory(): ApplicationFactory
    {
        return ApplicationFactory::new();
    }
}

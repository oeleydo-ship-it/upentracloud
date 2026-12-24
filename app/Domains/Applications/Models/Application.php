<?php

declare(strict_types=1);

namespace App\Domains\Applications\Models;

use App\Domains\Applications\Enums\AppType;
use App\Domains\BuildBoost\Enums\BoostSize;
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
 * @property string|null $database_choice mysql|postgresql|none, created on the first deploy; null works it out from the repository
 * @property string|null $repository_url
 * @property string $source git|template
 * @property string $repository_provider
 * @property string|null $repository_full_name
 * @property string|null $repository_token access token for cloning a private https repository (encrypted, never sent to the browser)
 * @property string $branch
 * @property bool $auto_deploy
 * @property string|null $pending_commit_sha pushed to the branch but not deployed (manual deploys)
 * @property string|null $pending_commit_message
 * @property Carbon|null $pending_commit_at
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
 * @property string|null $php_version
 * @property string|null $php_memory_limit
 * @property string $client_max_body_size
 * @property int $proxy_read_timeout
 * @property bool $force_https
 * @property bool $preview_url_disabled the free platform address is switched off (see PreviewUrl)
 * @property bool $security_headers
 * @property bool $maintenance_mode
 * @property bool $basic_auth_enabled
 * @property string|null $basic_auth_user
 * @property string|null $basic_auth_password_hash
 * @property string|null $deploy_script
 * @property string|null $build_command replaces `<package manager> run build` when set
 * @property string|null $start_command replaces `<package manager> run start` (Node) or the built binary (Rust, Go) when set
 * @property string|null $build_with Rust and Go: `toolchain` (default, on the server) or `docker` (from dockerfile_path)
 * @property string|null $dockerfile_path Rust and Go built with Docker: the Dockerfile to build, relative to the repository (default Dockerfile)
 * @property int|null $container_port the port the container listens on (default 3000)
 * @property BoostSize|null $build_boost build every deploy on a Build boost machine of this size
 * @property array{queue?: bool, horizon?: bool, reverb?: bool, reverb_port?: int|null}|null $laravel_services
 * @property array<int, string>|null $laravel_plugins
 * @property string|null $horizon_user
 * @property string|null $horizon_password
 * @property string|null $pulse_user
 * @property string|null $pulse_password
 * @property string|null $removal_error why removing a deleted app from its server last failed
 * @property Carbon|null $removal_failed_at
 * @property list<string>|null $removal_certificates
 * @property Carbon|null $created_at
 * @property-read Server $server
 */
class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use BelongsToTeam, HasFactory, HasPublicUlid, SoftDeletes;

    public const BASE_PATH = '/home/upentra/apps';

    protected $fillable = [
        'team_id', 'server_id', 'name', 'slug', 'type', 'php_version', 'source', 'detected_type', 'repository_url', 'repository_provider',
        'repository_full_name', 'branch', 'auto_deploy', 'port_blue', 'port_green', 'web_directory', 'health_check_path',
        'client_max_body_size', 'proxy_read_timeout', 'force_https', 'security_headers', 'maintenance_mode',
        'basic_auth_enabled', 'basic_auth_user', 'basic_auth_password_hash', 'deploy_script', 'build_command', 'start_command', 'build_with', 'dockerfile_path', 'container_port', 'build_boost',
        'laravel_services', 'laravel_plugins',
    ];

    protected $hidden = ['webhook_secret', 'deploy_key_private', 'live_slug', 'basic_auth_password_hash', 'horizon_password', 'pulse_password', 'repository_token'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'auto_deploy' => false,
        'client_max_body_size' => '64m',
        'proxy_read_timeout' => 300,
        'force_https' => true,
        'preview_url_disabled' => false,
        'security_headers' => false,
        'maintenance_mode' => false,
        'basic_auth_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => AppType::class,
            'detected_type' => AppType::class,
            'build_boost' => BoostSize::class,
            'auto_deploy' => 'boolean',
            'pending_commit_at' => 'datetime',
            'removal_failed_at' => 'datetime',
            'removal_certificates' => 'array',
            'proxy_read_timeout' => 'integer',
            'force_https' => 'boolean',
            'preview_url_disabled' => 'boolean',
            'security_headers' => 'boolean',
            'maintenance_mode' => 'boolean',
            'basic_auth_enabled' => 'boolean',
            'webhook_secret' => 'encrypted',
            'deploy_key_private' => 'encrypted',
            'horizon_password' => 'encrypted',
            'pulse_password' => 'encrypted',
            'repository_token' => 'encrypted',
            'laravel_services' => 'array',
            'laravel_plugins' => 'array',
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

    public const DEFAULT_CONTAINER_PORT = 3000;

    public const BUILD_WITH = ['toolchain', 'docker'];

    public const DATABASE_CHOICES = ['mysql', 'postgresql', 'none'];

    /** A Rust or Go app set to build from its Dockerfile instead of the toolchain on the server. */
    public function buildsWithDocker(): bool
    {
        return $this->build_with === 'docker';
    }

    /** Built and run as a container: Docker apps, marketplace apps, and Rust or Go apps built with Docker. */
    public function runsInDocker(?AppType $type = null): bool
    {
        $type ??= $this->effectiveType() ?? $this->type;

        return $this->isTemplate() || $type === AppType::Docker || ($type->isCompiled() && $this->buildsWithDocker());
    }

    /** The Dockerfile a Go or Rust service builds, relative to the repository root. */
    public function dockerfilePath(): string
    {
        return $this->dockerfile_path ?: 'Dockerfile';
    }

    /** The port the app's container listens on; it also gets it as PORT. */
    public function containerPort(): int
    {
        return $this->container_port ?: self::DEFAULT_CONTAINER_PORT;
    }

    public function path(): string
    {
        return self::BASE_PATH.'/'.$this->slug;
    }

    public function phpVersion(): string
    {
        $v = trim((string) ($this->php_version ?? ''));

        return $v !== '' ? $v : '8.4';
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

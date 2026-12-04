<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Models;

use App\Domains\Marketplace\Enums\TemplateCategory;
use Database\Factories\TemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A one-click app (spec §11). Platform-wide, managed by super admins; not team-scoped.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $icon
 * @property TemplateCategory $category
 * @property string $description
 * @property string $docker_template compose YAML with {{VAR}} placeholders
 * @property list<array{key: string, label: string, default: string|null, required: bool, generate: 'password'|'secret'|'none'}> $environment_variables
 * @property array{setup: 'credentials'|'first_visit', login_path: string, username: string|null, password: string|null, username_label: string, password_label: string, note: string|null}|null $admin_login how to sign in once installed (AdminLogin)
 * @property int $web_port
 * @property int $min_ram_mb
 * @property string $version
 * @property string $ready_path
 * @property int $ready_timeout
 * @property bool $is_active
 * @property string|null $source_file the database/templates file it was synced from
 * @property string|null $source_hash sha256 of that file when last synced
 * @property Carbon|null $edited_at when an admin last saved it; sync then holds file changes
 * @property bool $update_available its file changed after an admin edited it
 * @property Carbon|null $created_at
 */
class Template extends Model
{
    /** @use HasFactory<TemplateFactory> */
    use HasFactory;

    /** Filled in by Upentra on every install; templates can't declare them. */
    public const RESERVED = ['UPENTRA_PORT', 'UPENTRA_DOMAIN', 'UPENTRA_URL'];

    protected $fillable = [
        'name', 'slug', 'icon', 'category', 'description', 'docker_template', 'environment_variables', 'admin_login',
        'web_port', 'min_ram_mb', 'version', 'ready_path', 'ready_timeout', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'category' => TemplateCategory::class,
            'environment_variables' => 'array',
            'admin_login' => 'array',
            'web_port' => 'integer',
            'min_ram_mb' => 'integer',
            'ready_timeout' => 'integer',
            'is_active' => 'boolean',
            'edited_at' => 'datetime',
            'update_available' => 'boolean',
        ];
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @return list<string> placeholder names in order of first use */
    public function placeholders(): array
    {
        preg_match_all('/\{\{\s*([A-Z][A-Z0-9_]*)\s*\}\}/', $this->docker_template, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return HasMany<TemplateInstall, $this> */
    public function installs(): HasMany
    {
        return $this->hasMany(TemplateInstall::class)->withoutGlobalScopes();
    }

    protected static function newFactory(): TemplateFactory
    {
        return TemplateFactory::new();
    }
}

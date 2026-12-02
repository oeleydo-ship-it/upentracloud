<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which template (and version) an app was installed from.
 *
 * @property int $id
 * @property int $team_id
 * @property int $application_id
 * @property int $template_id
 * @property string $template_version
 * @property string $compose
 * @property array<string, string|null>|null $admin_login the app's admin sign-in, set up at install (encrypted)
 * @property-read Template $template
 * @property-read Application $application
 */
class TemplateInstall extends Model
{
    use BelongsToTeam;

    protected $fillable = ['team_id', 'application_id', 'template_id', 'template_version'];

    protected function casts(): array
    {
        return ['admin_login' => 'encrypted:array'];
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withoutGlobalScopes();
    }
}

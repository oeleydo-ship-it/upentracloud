<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A plugin change or remediation someone asked for, with its real outcome.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property int $application_id
 * @property int|null $user_id
 * @property string $kind plugin_install|plugin_activate|plugin_deactivate|plugin_update|theme_update|finding_ignore|finding_unignore
 * @property string|null $target
 * @property ActionStatus $status
 * @property string|null $message
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
class WpSecurityAction extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => ActionStatus::class, 'finished_at' => 'datetime'];
    }
}

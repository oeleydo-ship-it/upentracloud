<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Models;

use App\Domains\Applications\Models\Application;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What Upentra last learned about one WordPress app: versions, plugins and themes from
 * WP-CLI, readiness, and the score of the last completed vulnerability scan.
 *
 * @property int $id
 * @property int $team_id
 * @property int $application_id
 * @property string|null $wp_version
 * @property array{checked?: bool, version?: string|null, type?: string|null}|null $core_update
 * @property list<array{slug: string, name: string, status: string, version: string, update_version: string|null}>|null $plugins
 * @property list<array{slug: string, name: string, status: string, version: string, update_version: string|null}>|null $themes
 * @property Carbon|null $inventory_at
 * @property array{state: string, message: string, checks: list<array{key: string, label: string, ok: bool}>, checked_at?: string}|null $readiness
 * @property int|null $score null until a vulnerability scan has completed
 * @property array<string, mixed>|null $score_breakdown
 * @property int|null $last_scan_id
 * @property Carbon|null $scanned_at
 */
class WpSecurityState extends Model
{
    use BelongsToTeam;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'core_update' => 'array',
            'plugins' => 'array',
            'themes' => 'array',
            'inventory_at' => 'datetime',
            'readiness' => 'array',
            'score' => 'integer',
            'score_breakdown' => 'array',
            'scanned_at' => 'datetime',
        ];
    }

    public static function for(Application $app): self
    {
        return self::withoutTeamScope()->firstOrCreate(
            ['application_id' => $app->id],
            ['team_id' => $app->team_id],
        );
    }
}

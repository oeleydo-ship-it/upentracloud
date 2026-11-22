<?php

declare(strict_types=1);

namespace App\Domains\Teams\Tenancy;

use App\Domains\Teams\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Row-level tenancy: queries are limited to the current team and new rows
 * get the current team's id.
 *
 * @mixin Model
 */
trait BelongsToTeam
{
    public static function bootBelongsToTeam(): void
    {
        static::addGlobalScope(new TeamScope);

        static::creating(function (Model $model): void {
            if ($model->getAttribute('team_id') === null) {
                $model->setAttribute('team_id', app(CurrentTeam::class)->get()?->id);
            }
        });
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return Builder<static>
     */
    public static function withoutTeamScope(): Builder
    {
        return static::query()->withoutGlobalScope(TeamScope::class);
    }
}

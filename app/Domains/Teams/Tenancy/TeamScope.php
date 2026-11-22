<?php

declare(strict_types=1);

namespace App\Domains\Teams\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
final class TeamScope implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $currentTeam = app(CurrentTeam::class);

        if ($currentTeam->isBypassed()) {
            return;
        }

        // Fail closed: with no team resolved (guest, job, console) nothing is visible
        // unless the caller explicitly bypasses scoping.
        $teamId = $currentTeam->id();

        $teamId === null
            ? $builder->whereRaw('1 = 0')
            : $builder->where($model->qualifyColumn('team_id'), $teamId);
    }
}

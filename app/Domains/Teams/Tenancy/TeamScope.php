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
        $teamId = app(CurrentTeam::class)->id();

        if ($teamId !== null) {
            $builder->where($model->qualifyColumn('team_id'), $teamId);
        }
    }
}

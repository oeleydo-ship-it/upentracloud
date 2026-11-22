<?php

declare(strict_types=1);

namespace App\Domains\Applications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $application_id
 * @property string $name
 */
class Environment extends Model
{
    protected $fillable = ['application_id', 'name'];

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class)->withoutGlobalScopes();
    }

    /**
     * @return HasMany<EnvironmentVariable, $this>
     */
    public function variables(): HasMany
    {
        return $this->hasMany(EnvironmentVariable::class)->orderBy('key');
    }
}

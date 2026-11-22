<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's connection to a Git host (GitHub). The OAuth token is encrypted and never serialised.
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property string $username
 * @property string $token
 * @property string|null $scopes
 */
class SourceControlAccount extends Model
{
    protected $fillable = ['user_id', 'provider', 'provider_user_id', 'username', 'token', 'scopes'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

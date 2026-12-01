<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signs a user out everywhere except, optionally, the current session: deletes their
 * stored sessions and cycles the remember-me token so old "remember me" cookies stop
 * working. With a non-database session driver, the AuthenticateSession middleware still
 * ends other sessions once the password hash changes.
 */
final class RevokeUserSessions
{
    /** @return int how many stored sessions were deleted */
    public function handle(User $user, ?string $keepSessionId = null): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($keepSessionId !== null, fn ($query) => $query->where('id', '!=', $keepSessionId))
            ->delete();
    }
}

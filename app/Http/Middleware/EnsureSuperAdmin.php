<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin area controls every team, provider token and server, so a password alone is not
 * enough: super admins must have two-factor authentication or a passkey before they get in.
 */
class EnsureSuperAdmin
{
    public const string SECOND_FACTOR_MESSAGE = 'The admin area needs two-factor authentication or a passkey. Set one up below, then open Admin again.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_super_admin, 403);

        if (! $user->hasSecondFactor()) {
            if ($request->expectsJson()) {
                abort(403, self::SECOND_FACTOR_MESSAGE);
            }

            Inertia::flash('toast', ['type' => 'warning', 'message' => self::SECOND_FACTOR_MESSAGE]);

            return redirect()->route('security.edit');
        }

        return $next($request);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Platform\Actions\SuspendUser;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a suspended account's session on its next request, whether it signed in with a
 * password, a passkey or a remember-me cookie, and refuses its API tokens.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        // API routes authenticate with Sanctum after group middleware, so ask that guard too.
        $user = $request->user() ?? ($request->is('api/*') ? Auth::guard('sanctum')->user() : null);

        if (! $user instanceof User || ! $user->isSuspended()) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => SuspendUser::SIGN_IN_MESSAGE], 403);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->withErrors(['email' => SuspendUser::SIGN_IN_MESSAGE]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Root-level tools (terminals, consoles, file writes) and deletes ask the user to confirm
 * it's them (password or 2FA code) if they haven't in the last `security.step_up_seconds`,
 * so a hijacked session alone doesn't give root on every server. Uses Laravel's own
 * confirmation timestamp, so Fortify's confirm-password page counts too.
 */
class RequireStepUp
{
    public const SESSION_KEY = 'auth.password_confirmed_at';

    public const MESSAGE = "Confirm it's you to continue.";

    public function handle(Request $request, Closure $next): Response
    {
        $confirmedAt = (int) $request->session()->get(self::SESSION_KEY, 0);

        if (now()->getTimestamp() - $confirmedAt < (int) config('security.step_up_seconds')) {
            return $next($request);
        }

        if ($request->header('X-Inertia')) {
            return back()->withErrors(['confirm_identity' => self::MESSAGE]);
        }

        if ($request->expectsJson()) {
            return response()->json(['error' => self::MESSAGE, 'confirm' => true], 423);
        }

        return redirect()->guest(route('password.confirm'));
    }
}

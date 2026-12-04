<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a super admin out after `security.super_admin_idle_minutes` without a request, so an
 * unattended browser doesn't keep platform-wide access for the whole session lifetime.
 */
class ExpireIdleSuperAdminSessions
{
    public const KEY = 'security.last_seen_at';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->is_super_admin || ! $request->hasSession()) {
            return $next($request);
        }

        $minutes = (int) config('security.super_admin_idle_minutes');
        $lastSeen = $request->session()->get(self::KEY);

        if (is_int($lastSeen) && now()->getTimestamp() - $lastSeen > $minutes * 60) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Your session has ended. Sign in again.'], 401);
            }

            return redirect('/login')->with('status', "You were signed out after {$minutes} minutes without activity.");
        }

        // Polling the page does on its own (the alert bell, the health page) isn't the user
        // being active, or an open tab would never time out.
        if ($request->header('X-Upentra-Background') !== '1' || ! is_int($lastSeen)) {
            $request->session()->put(self::KEY, now()->getTimestamp());
        }

        return $next($request);
    }
}

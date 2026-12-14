<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Keeps "send me back where I was" after signing in from ending on a 404.
 *
 * The auth middleware remembers the URL a signed-out request asked for (`url.intended`) and
 * sign-in redirects there. Two things made that a "404 Not Found" popup over the login page:
 * a background request (an Inertia link prefetch on hover, a partial-reload poll, a fetch)
 * was remembered as if the user had opened it, and the remembered record (a deleted app, say)
 * could be gone by the time they signed in.
 */
final class SignInRedirect
{
    /** Session flash set by the sign-in itself, so only the redirect that follows it is affected. */
    public const FRESH = 'auth.fresh_sign_in';

    /**
     * Sends a signed-out background request to the login page without remembering its URL.
     * Page visits (full loads and Inertia link clicks) fall through to Laravel's default.
     */
    public static function unauthenticated(AuthenticationException $e, Request $request): ?RedirectResponse
    {
        if ($request->expectsJson() || ! self::isBackground($request)) {
            return null;
        }

        return redirect()->to($e->redirectTo($request) ?? route('login'));
    }

    /** A missing page right after signing in opens the dashboard instead of a 404. */
    public static function notFound(NotFoundHttpException $e, Request $request): ?RedirectResponse
    {
        if (! $request->isMethod('GET') || ! $request->hasSession() || ! $request->session()->get(self::FRESH)) {
            return null;
        }

        $request->session()->forget(self::FRESH);

        return redirect()->to(config('fortify.home', '/dashboard'));
    }

    public static function markFresh(): void
    {
        if (app()->bound('request') && request()->hasSession()) {
            request()->session()->flash(self::FRESH, true);
        }
    }

    private static function isBackground(Request $request): bool
    {
        return $request->header('Purpose') === 'prefetch'
            || $request->header('Sec-Purpose') === 'prefetch'
            || $request->hasHeader('X-Inertia-Partial-Data')
            || $request->hasHeader('X-Inertia-Partial-Except')
            || ($request->ajax() && ! $request->hasHeader('X-Inertia'));
    }
}

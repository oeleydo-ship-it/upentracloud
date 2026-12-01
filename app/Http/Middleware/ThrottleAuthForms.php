<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify only rate-limits sign-in, two-factor and passkeys. This applies the named
 * limiters from FortifyServiceProvider to its other unauthenticated forms, which would
 * otherwise allow unlimited sign-ups and reset-email floods.
 */
class ThrottleAuthForms
{
    /** @var array<string, string> route name => limiter name */
    private const LIMITERS = [
        'register.store' => 'register',
        'password.email' => 'password-reset-link',
        'password.update' => 'password-reset',
    ];

    public function __construct(private readonly ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limiter = self::LIMITERS[$request->route()?->getName() ?? ''] ?? null;

        if ($limiter === null || ! $request->isMethod('POST')) {
            return $next($request);
        }

        return $this->throttle->handle($request, $next, $limiter);
    }
}

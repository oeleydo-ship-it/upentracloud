<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser hardening headers for every web response: no framing (clickjacking), no MIME
 * sniffing, no full URLs leaked to other sites, an isolated browsing context, and HSTS
 * once the request arrived over HTTPS. Sign-in pages are also kept out of shared caches.
 */
class SecurityHeaders
{
    /** Route names whose pages carry credentials or one-time tokens. */
    private const NO_STORE_ROUTES = [
        'login', 'register', 'password.request', 'password.reset', 'password.confirm',
        'two-factor.login', 'security.edit', 'verification.notice',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->remove('X-Powered-By');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if (in_array($request->route()?->getName(), self::NO_STORE_ROUTES, true)) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}

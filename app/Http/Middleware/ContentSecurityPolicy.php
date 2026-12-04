<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Laravel\Horizon\Horizon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nonce-based Content-Security-Policy: only the panel's own scripts and scripts carrying this
 * request's nonce run, so injected markup can't run code as the signed-in user. Inline styles
 * stay allowed (React style props, Radix and xterm add them without a nonce). The mode comes
 * from config/csp.php: report-only first, then enforce.
 */
class ContentSecurityPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = config('csp.mode');

        if ($mode === 'off') {
            return $next($request);
        }

        $nonce = Vite::useCspNonce();
        Horizon::cspNonce($nonce);
        $response = $next($request);

        $header = $mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
        $response->headers->set($header, self::policy($nonce));

        return $response;
    }

    public static function policy(string $nonce): string
    {
        // While `npm run dev` runs, scripts and hot-reload come from the Vite server.
        $dev = Vite::isRunningHot() ? rtrim((string) file_get_contents(Vite::hotFile())) : null;

        // CSP source expressions can't name an IPv6 address (`http://[::1]:5173`), so a dev
        // server listening on one is allowed by scheme instead. Development only.
        if ($dev !== null && str_contains($dev, '://[')) {
            $dev = strtok($dev, '/');
        }
        $devSocket = $dev !== null ? preg_replace('#^http#', 'ws', $dev) : null;

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", "'nonce-{$nonce}'", $dev],
            'style-src' => ["'self'", "'unsafe-inline'", $dev],
            'img-src' => ["'self'", 'data:', 'blob:', 'https:'],
            'font-src' => ["'self'", 'data:', $dev],
            'connect-src' => ["'self'", ...config('csp.connect_src', []), $dev, $devSocket],
            'frame-ancestors' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'", 'https://github.com', 'https://checkout.stripe.com', 'https://billing.stripe.com'],
            'object-src' => ["'none'"],
            'report-uri' => ['/csp-report'],
        ];

        return collect($directives)
            ->map(fn (array $sources, string $name) => $name.' '.implode(' ', array_filter($sources)))
            ->implode('; ');
    }
}

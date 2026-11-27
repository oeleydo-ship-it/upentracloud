<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lightweight request-level WAF checking bad-bot user-agents, path traversal,
 * and common SQLi/XSS payloads when enabled in platform settings.
 */
class WebApplicationFirewall
{
    private const BAD_BOTS = [
        'sqlmap',
        'nikto',
        'acunetix',
        'masscan',
        'nmap scripting engine',
    ];

    private const PATTERNS = [
        '/\.\.[\/\\\\]\.\.[\/\\\\]/i',
        '/union\s+(all\s+)?select\s+/i',
        '/<\s*script\b[^>]*>/i',
        '/javascript\s*:/i',
        '/\b(benchmark|sleep)\s*\(\s*\d+/i',
    ];

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly SecurityEventRecorder $security,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) $this->settings->get(PlatformSettingKey::WafEnabled)) {
            return $next($request);
        }

        $ua = strtolower((string) $request->userAgent());
        foreach (self::BAD_BOTS as $bot) {
            if ($ua !== '' && str_contains($ua, $bot)) {
                return $this->block($request, 'bad_bot');
            }
        }

        $target = rawurldecode($request->getRequestUri());
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $target) === 1) {
                return $this->block($request, 'suspicious_uri');
            }
        }

        return $next($request);
    }

    private function block(Request $request, string $reason): Response
    {
        $this->security->record('waf.blocked', $request->user(), [
            'reason' => $reason,
            'path' => $request->path(),
            'ip' => $request->ip(),
        ]);

        abort(403, 'Request blocked by security policy.');
    }
}

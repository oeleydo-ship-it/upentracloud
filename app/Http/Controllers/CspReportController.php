<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Receives browsers' Content-Security-Policy violation reports (the classic `csp-report`
 * body and the Reporting API's array). Public and unauthenticated, so only three fields are
 * logged, with query strings and fragments removed: they can carry tokens.
 */
class CspReportController extends Controller
{
    public const MAX_BYTES = 8192;

    public function __invoke(Request $request): Response
    {
        if (strlen($request->getContent()) > self::MAX_BYTES) {
            return response()->noContent(413);
        }

        $body = json_decode($request->getContent(), true);
        $reports = match (true) {
            is_array($body) && isset($body['csp-report']) && is_array($body['csp-report']) => [$body['csp-report']],
            is_array($body) && array_is_list($body) => array_filter(array_map(fn ($r) => is_array($r) ? ($r['body'] ?? null) : null, $body), 'is_array'),
            default => [],
        };

        foreach (array_slice($reports, 0, 10) as $report) {
            Log::warning('CSP violation', [
                'directive' => self::text($report['violated-directive'] ?? $report['effectiveDirective'] ?? null),
                'blocked' => self::uri($report['blocked-uri'] ?? $report['blockedURL'] ?? null),
                'document' => self::uri($report['document-uri'] ?? $report['documentURL'] ?? null),
            ]);
        }

        return response()->noContent();
    }

    private static function uri(mixed $value): ?string
    {
        $text = self::text($value);

        return $text === null ? null : preg_replace('/[?#].*$/s', '', $text);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? mb_substr($value, 0, 300) : null;
    }
}

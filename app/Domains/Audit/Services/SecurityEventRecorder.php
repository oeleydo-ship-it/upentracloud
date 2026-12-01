<?php

declare(strict_types=1);

namespace App\Domains\Audit\Services;

use App\Domains\Audit\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Types: login.failed, login.succeeded, two_factor.enabled, two_factor.disabled,
 * api_token.created, api_token.revoked, password.reset, password.changed,
 * sessions.revoked.
 */
final class SecurityEventRecorder
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $type, ?User $user, array $meta = []): SecurityEvent
    {
        $request = request();

        return SecurityEvent::query()->create([
            'user_id' => $user?->id,
            'type' => $type,
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 509),
            'meta' => $meta === [] ? null : AuditLogger::redact($meta),
        ]);
    }
}

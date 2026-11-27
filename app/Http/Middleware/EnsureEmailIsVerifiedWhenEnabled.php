<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Http\Request;

/**
 * Enforces email verification when enabled in platform settings (off by default in local dev).
 */
class EnsureEmailIsVerifiedWhenEnabled extends EnsureEmailIsVerified
{
    public function __construct(private readonly PlatformSettings $settings) {}

    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if (! (bool) $this->settings->get(PlatformSettingKey::EmailVerificationEnabled)) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}

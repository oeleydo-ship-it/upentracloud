<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cashier only checks Stripe's signature when a webhook secret is configured, so without
 * one it would accept forged events (free plans, cancelled dunning, suspended victims).
 * Fail closed: no secret, no webhooks.
 */
final class RequireStripeWebhookSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('cashier.webhook.secret');

        if (! is_string($secret) || $secret === '') {
            report(new \RuntimeException('Stripe webhook refused: STRIPE_WEBHOOK_SECRET is not set.'));

            abort(403, 'Webhook signing secret not configured.');
        }

        return $next($request);
    }
}

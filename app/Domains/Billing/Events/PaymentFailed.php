<?php

declare(strict_types=1);

namespace App\Domains\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Stripe couldn't collect an invoice for this team. Handlers must be idempotent: Stripe retries. */
final class PaymentFailed
{
    use Dispatchable;

    public function __construct(public readonly int $teamId) {}
}

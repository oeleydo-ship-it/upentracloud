<?php

declare(strict_types=1);

namespace App\Domains\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** An invoice of this team was paid. Handlers must be idempotent: Stripe retries. */
final class InvoicePaid
{
    use Dispatchable;

    public function __construct(public readonly int $teamId) {}
}

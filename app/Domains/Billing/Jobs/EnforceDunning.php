<?php

declare(strict_types=1);

namespace App\Domains\Billing\Jobs;

use App\Domains\Billing\Services\Dunning;

/** Daily: suspends or deletes managed servers of teams whose unpaid-invoice period ended. */
final class EnforceDunning
{
    public function handle(): void
    {
        app(Dunning::class)->enforce();
    }
}

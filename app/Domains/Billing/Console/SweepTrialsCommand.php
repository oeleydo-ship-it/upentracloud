<?php

declare(strict_types=1);

namespace App\Domains\Billing\Console;

use App\Domains\Billing\Services\Trials;
use Illuminate\Console\Command;

/**
 * Hourly: reminds owners of free trials without a card that end within a few days, and moves
 * teams whose trial ran out to Free. Card trials are Stripe's: its webhooks report them.
 */
final class SweepTrialsCommand extends Command
{
    protected $signature = 'billing:trials';

    protected $description = 'Remind and expire free trials that started without a card';

    public function handle(Trials $trials): int
    {
        $trials->sweep();

        return self::SUCCESS;
    }
}

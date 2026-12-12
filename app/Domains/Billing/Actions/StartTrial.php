<?php

declare(strict_types=1);

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\Trials;
use App\Domains\Teams\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Starts a plan's free trial without a card, at once and without Stripe. Plans whose trial
 * needs a card start theirs through Stripe Checkout (StartCheckout) instead.
 */
final class StartTrial
{
    public function __construct(private readonly Trials $trials) {}

    /** @throws ValidationException */
    public function handle(Team $team, Plan $plan): void
    {
        if ($plan->slug === Plan::FREE || ! $plan->is_active || $plan->trial_days < 1) {
            throw ValidationException::withMessages(['plan' => 'This plan has no free trial.']);
        }

        if ($plan->trialRequiresCard()) {
            throw ValidationException::withMessages(['plan' => "This plan's trial needs a card: choose it to go to checkout."]);
        }

        if (! $plan->purchasable() && ! $plan->purchasable(Plan::YEAR)) {
            throw ValidationException::withMessages(['plan' => "This plan isn't available yet."]);
        }

        StartCheckout::ensureNotOwnedForLife($team, $plan);

        // The team row lock makes two concurrent starts take one trial between them.
        DB::transaction(function () use ($team, $plan): void {
            $locked = Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();

            if ($locked->subscription('default')?->valid() === true) {
                throw ValidationException::withMessages(['plan' => 'You already have a subscription.']);
            }

            if (($reason = Trials::ineligibility($locked)) !== null) {
                throw ValidationException::withMessages(['plan' => $reason]);
            }

            $this->trials->startLocal($locked, $plan);
        });
    }
}

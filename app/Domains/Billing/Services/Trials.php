<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Notifications\TrialEnded;
use App\Domains\Billing\Notifications\TrialEndingSoon;
use App\Domains\Notifications\Notifications\TeamNotification;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * Free trials of paid plans. A plan's trial either collects a card first (Stripe Checkout
 * with trial days: Stripe charges when it ends unless the customer cancels) or not (a local
 * trial: the team is on `trial_plan_id` until `trial_ends_at`, then back on Free unless it
 * added a card in the meantime). Either kind, a team gets one trial, and so does the user
 * who owns it, across all the teams they own. A team that ever subscribed or bought a plan
 * for life gets none.
 *
 * When a trial without a card ends, nothing is deleted: like any downgrade, items beyond
 * Free's limits keep working and only new ones are refused (PlanLimitGuard).
 */
final class Trials
{
    /** Days before the end of a trial without a card that owners are reminded. */
    public const REMIND_DAYS = 3;

    public function __construct(private readonly AuditLogger $audit) {}

    /** The plan of a running trial without a card, or null. */
    public static function localPlan(Team $team): ?Plan
    {
        if ($team->trial_plan_id === null || $team->trial_ends_at === null || $team->trial_ends_at->isPast()) {
            return null;
        }

        return Plan::query()->find($team->trial_plan_id);
    }

    /** Why the team can't start a free trial, or null when it can. */
    public static function ineligibility(Team $team): ?string
    {
        if ($team->trial_used_at !== null || $team->trial_plan_id !== null) {
            return 'This team has already used its free trial.';
        }

        if ($team->lifetime_plan_id !== null || $team->subscriptions()->where('type', 'default')->exists()) {
            return 'Free trials are for teams that have never had a paid plan.';
        }

        $owner = User::query()->find($team->owner_id);

        if ($owner?->trial_used_at !== null) {
            return "You've already used a free trial on another team.";
        }

        return null;
    }

    /**
     * Trial days for a Stripe Checkout of $plan: what's left of a running trial without a card
     * (adding the card doesn't shorten it), else the plan's trial for an eligible team, else 0.
     */
    public static function checkoutDays(Team $team, Plan $plan): int
    {
        if (self::localPlan($team) !== null) {
            return max(1, self::daysLeft($team->trial_ends_at));
        }

        return $plan->trial_days > 0 && self::ineligibility($team) === null ? $plan->trial_days : 0;
    }

    /**
     * The running trial, either kind, for the billing page and the banner.
     *
     * @return array{kind: 'card'|'no_card', plan: string, endsAt: string, daysLeft: int}|null
     */
    public static function status(Team $team): ?array
    {
        $subscription = $team->subscription('default');

        if ($subscription !== null && $subscription->valid() && $subscription->onTrial() && $subscription->trial_ends_at !== null) {
            return ['kind' => 'card', 'plan' => TeamPlan::for($team)->name, 'endsAt' => $subscription->trial_ends_at->toIso8601String(), 'daysLeft' => self::daysLeft($subscription->trial_ends_at)];
        }

        $plan = self::localPlan($team);

        return $plan === null ? null : ['kind' => 'no_card', 'plan' => $plan->name, 'endsAt' => (string) $team->trial_ends_at?->toIso8601String(), 'daysLeft' => self::daysLeft($team->trial_ends_at)];
    }

    /** Starts a trial without a card. Callers check eligibility (StartTrial). */
    public function startLocal(Team $team, Plan $plan): void
    {
        $team->forceFill([
            'trial_plan_id' => $plan->id, 'trial_ends_at' => now()->addDays($plan->trial_days),
            'trial_used_at' => now(), 'trial_reminded_at' => null, 'trial_ended_at' => null,
        ])->save();
        self::markOwnerUsed($team);
        $this->audit->record('billing.trial_started', $team, ['plan' => $plan->slug, 'days' => $plan->trial_days, 'card' => false], $team);
    }

    /**
     * Stripe reports the team's plan subscription: a card trial uses up the team's and its
     * owner's trial, and a running trial without a card is over (the subscription carries on).
     */
    public function subscribed(Team $team, bool $trialing): void
    {
        $changes = [];

        if ($trialing && $team->trial_used_at === null) {
            $changes['trial_used_at'] = now();
        }

        if ($team->trial_plan_id !== null) {
            $changes += ['trial_plan_id' => null, 'trial_ends_at' => null, 'trial_reminded_at' => null];
        }

        if ($changes !== []) {
            $team->forceFill($changes)->save();
        }

        if ($trialing) {
            self::markOwnerUsed($team);
        }
    }

    /** Stripe's customer.subscription.trial_will_end: tell owners once that the card is charged soon. */
    public function cardTrialEndsSoon(Team $team, CarbonInterface $endsAt, ?string $planName = null): void
    {
        if ($team->trial_reminded_at !== null) {
            return; // Stripe retries and replays events
        }

        $team->forceFill(['trial_reminded_at' => now()])->save();
        self::owners($team, new TrialEndingSoon($team->name, $planName ?? TeamPlan::for($team)->name, $endsAt->toFormattedDayDateString(), true, route('teams.billing.show', $team)));
    }

    /** A card trial was cancelled before it turned into a paid subscription. */
    public function cardTrialCancelled(Team $team, string $planName): void
    {
        if ($team->trial_ended_at !== null) {
            return;
        }

        $team->forceFill(['trial_ended_at' => now()])->save();
        $this->audit->record('billing.trial_ended', $team, ['plan' => $planName, 'card' => true], $team);
        self::owners($team, new TrialEnded($team->name, $planName, true, route('teams.billing.show', $team)));
    }

    /** Hourly: reminds owners of trials without a card that end soon, and ends those that ran out. */
    public function sweep(): void
    {
        Team::query()->whereNotNull('trial_plan_id')->whereNull('trial_reminded_at')
            ->where('trial_ends_at', '>', now())->where('trial_ends_at', '<=', now()->addDays(self::REMIND_DAYS))
            ->lazyById()->each(function (Team $team): void {
                if ($team->subscription('default')?->valid() === true) {
                    return;
                }

                $plan = Plan::query()->find($team->trial_plan_id);
                $team->forceFill(['trial_reminded_at' => now()])->save();
                self::owners($team, new TrialEndingSoon($team->name, (string) $plan?->name, (string) $team->trial_ends_at?->toFormattedDayDateString(), false, route('teams.billing.show', $team)));
            });

        Team::query()->whereNotNull('trial_plan_id')->where('trial_ends_at', '<=', now())
            ->lazyById()->each(function (Team $team): void {
                $plan = Plan::query()->find($team->trial_plan_id);
                $subscribed = $team->subscription('default')?->valid() === true;
                // trial_ends_at stays: Cashier's generic trial reads it, and it has passed.
                $team->forceFill(['trial_plan_id' => null, 'trial_ended_at' => $subscribed ? null : now()])->save();

                if ($subscribed) {
                    return;
                }

                $this->audit->record('billing.trial_ended', $team, ['plan' => $plan?->slug, 'card' => false, 'now_on' => TeamPlan::for($team)->slug], $team);
                self::owners($team, new TrialEnded($team->name, (string) $plan?->name, false, route('teams.billing.show', $team)));
            });
    }

    /** Whole days left, rounded up: a trial ending this afternoon has 1 day left. */
    public static function daysLeft(?CarbonInterface $endsAt): int
    {
        return $endsAt === null ? 0 : (int) max(0, ceil(Carbon::now()->diffInSeconds($endsAt, false) / 86400));
    }

    private static function markOwnerUsed(Team $team): void
    {
        User::query()->whereKey($team->owner_id)->whereNull('trial_used_at')->update(['trial_used_at' => now()]);
    }

    private static function owners(Team $team, TeamNotification $notification): void
    {
        Notification::send($team->members()->wherePivot('role', TeamRole::Owner->value)->get(), $notification);
    }
}

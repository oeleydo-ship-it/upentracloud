<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Billing\Actions\BuyLifetime;
use App\Domains\Billing\Actions\ChangePlan;
use App\Domains\Billing\Actions\StartCheckout;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\ManagedServerBilling;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Billing\Services\UsageMeter;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Plan, usage and payments. Every member sees the plan; only owners can pay (spec §4.3). */
class BillingController extends Controller
{
    public function current(): RedirectResponse
    {
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();

        return to_route('teams.billing.show', $team);
    }

    public function show(Team $team, UsageMeter $meter, PlanLimitGuard $limits, ManagedServerBilling $managed): Response
    {
        Gate::authorize('view', $team);
        $plan = TeamPlan::for($team);
        $subscription = $team->subscription('default');
        $subscribed = $subscription?->valid() === true;
        $trialEligible = $team->subscriptions()->where('type', 'default')->doesntExist();

        return Inertia::render('teams/billing', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'plan' => self::plan($plan, $trialEligible),
            'plans' => Plan::query()->where('is_active', true)->orderBy('sort')->get()->map(fn (Plan $p) => self::plan($p, $trialEligible))->values()->all(),
            'subscribed' => $subscribed,
            // month or year for a subscription, lifetime for a plan bought once.
            'interval' => TeamPlan::interval($team),
            'lifetimePurchasedAt' => $team->lifetime_purchased_at?->toIso8601String(),
            'trialEndsAt' => $subscribed && $subscription?->onTrial() ? $subscription->trial_ends_at?->toIso8601String() : null,
            'pastDue' => $team->past_due_since !== null,
            'usage' => $meter->currentMonth($team),
            // Managed servers bought one by one, each billed monthly apart from the plan.
            'managedServers' => $managed->summary($team),
            'quotas' => $limits->quotas($team),
            'can' => ['manageBilling' => Gate::allows('manageBilling', $team)],
        ]);
    }

    public function checkout(Request $request, Team $team, StartCheckout $checkout): HttpResponse
    {
        Gate::authorize('manageBilling', $team);
        $plan = $this->plan_($request);

        return Inertia::location($checkout->handle($team, $plan, $this->interval($request)));
    }

    public function lifetime(Request $request, Team $team, BuyLifetime $buy): HttpResponse
    {
        Gate::authorize('manageBilling', $team);

        return Inertia::location($buy->handle($team, $this->plan_($request)));
    }

    public function changePlan(Request $request, Team $team, ChangePlan $change): RedirectResponse
    {
        Gate::authorize('manageBilling', $team);
        $plan = $this->plan_($request);
        $interval = $this->interval($request);
        $change->handle($team, $plan, $interval);
        $period = $interval === Plan::YEAR ? 'yearly' : 'monthly';
        Inertia::flash('toast', ['type' => 'success', 'message' => "You're on the {$plan->name} plan, billed {$period}."]);

        return back();
    }

    public function portal(Team $team, BillingGateway $gateway): HttpResponse
    {
        Gate::authorize('manageBilling', $team);

        return Inertia::location($gateway->portalUrl($team, route('teams.billing.show', $team)));
    }

    private function plan_(Request $request): Plan
    {
        $slug = (string) $request->validate(['plan' => ['required', 'string', 'max:30']])['plan'];

        return Plan::query()->where('slug', $slug)->where('is_active', true)->first()
            ?? throw ValidationException::withMessages(['plan' => 'Choose one of the plans.']);
    }

    /** Monthly unless the request asks for yearly billing. */
    private function interval(Request $request): string
    {
        return (string) ($request->validate(['interval' => ['sometimes', 'string', Rule::in(Plan::INTERVALS)]])['interval'] ?? Plan::MONTH);
    }

    /** @return array<string, mixed> */
    private static function plan(Plan $plan, bool $trialEligible): array
    {
        return [
            'slug' => $plan->slug,
            'name' => $plan->name,
            'priceMonthly' => $plan->price_monthly,
            'priceYearly' => $plan->price_yearly,
            'priceLifetime' => $plan->price_lifetime,
            'available' => $plan->purchasable(),
            'availableYearly' => $plan->purchasable(Plan::YEAR),
            'availableLifetime' => $plan->purchasable(Plan::LIFETIME),
            'trialDays' => $plan->trial_days,
            // The trial applies to a team's first subscription only.
            'trialOffered' => $trialEligible && $plan->trial_days > 0,
            'limits' => [
                'servers' => $plan->max_servers,
                'apps' => $plan->max_apps,
                'deploysPerMonth' => $plan->max_deploys_per_month,
                'members' => $plan->max_members,
                'databases' => $plan->max_databases,
                'domains' => $plan->max_domains,
                'backupSchedules' => $plan->max_backup_schedules,
                'backupRetentionDays' => $plan->max_backup_retention_days,
                'apiTokens' => $plan->max_api_tokens,
                'apiRequestsPerMinute' => $plan->api_requests_per_minute,
            ],
            'features' => PlanLimitGuard::planFeatures($plan),
            'prioritySupport' => $plan->priority_support,
        ];
    }
}

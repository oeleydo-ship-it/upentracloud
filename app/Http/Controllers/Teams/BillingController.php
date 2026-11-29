<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Billing\Actions\ChangePlan;
use App\Domains\Billing\Actions\StartCheckout;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Billing\Services\UsageMeter;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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

    public function show(Team $team, UsageMeter $meter, PlanLimitGuard $limits): Response
    {
        Gate::authorize('view', $team);
        $plan = TeamPlan::for($team);

        return Inertia::render('teams/billing', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'plan' => self::plan($plan),
            'plans' => Plan::query()->where('is_active', true)->orderBy('sort')->get()->map(fn (Plan $p) => self::plan($p))->values()->all(),
            'subscribed' => $team->subscription('default')?->valid() === true,
            'pastDue' => $team->past_due_since !== null,
            'usage' => $meter->currentMonth($team),
            'quotas' => $limits->quotas($team),
            'can' => ['manageBilling' => Gate::allows('manageBilling', $team)],
        ]);
    }

    public function checkout(Request $request, Team $team, StartCheckout $checkout): HttpResponse
    {
        Gate::authorize('manageBilling', $team);
        $plan = $this->plan_($request);

        return Inertia::location($checkout->handle($team, $plan));
    }

    public function changePlan(Request $request, Team $team, ChangePlan $change): RedirectResponse
    {
        Gate::authorize('manageBilling', $team);
        $plan = $this->plan_($request);
        $change->handle($team, $plan);
        Inertia::flash('toast', ['type' => 'success', 'message' => "You're on the {$plan->name} plan."]);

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

    /** @return array<string, mixed> */
    private static function plan(Plan $plan): array
    {
        return [
            'slug' => $plan->slug,
            'name' => $plan->name,
            'priceMonthly' => $plan->price_monthly,
            'available' => $plan->purchasable(),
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

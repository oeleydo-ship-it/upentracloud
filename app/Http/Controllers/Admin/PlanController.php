<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Plans (limits, prices, Stripe prices, free trials) and the unpaid-invoice and trial settings. */
class PlanController extends Controller
{
    /** Plan fields an update may leave out (kept as they are). */
    private const OPTIONAL = [
        'max_databases', 'max_domains', 'max_backup_schedules', 'max_backup_retention_days', 'max_api_tokens',
        'api_requests_per_minute', 'api_access', 'ip_allowlist', 'hourly_backups', 'priority_support',
        'trial_days', 'trial_requires_card', 'price_yearly', 'yearly_stripe_price_id', 'price_lifetime', 'lifetime_stripe_price_id',
        'build_boost', 'build_boost_free_minutes',
    ];

    public function index(PlatformSettings $settings): Response
    {
        $teams = TeamPlan::teamCounts();

        return Inertia::render('admin/plans', [
            'plans' => Plan::query()->orderBy('sort')->get()->map(fn (Plan $p) => [
                'ulid' => $p->ulid, 'slug' => $p->slug, 'name' => $p->name,
                'maxServers' => $p->max_servers, 'maxApps' => $p->max_apps,
                'maxDeploysPerMonth' => $p->max_deploys_per_month, 'maxMembers' => $p->max_members,
                'maxDatabases' => $p->max_databases, 'maxDomains' => $p->max_domains,
                'maxBackupSchedules' => $p->max_backup_schedules, 'maxBackupRetentionDays' => $p->max_backup_retention_days,
                'maxApiTokens' => $p->max_api_tokens, 'apiRequestsPerMinute' => $p->api_requests_per_minute,
                'apiAccess' => $p->api_access, 'ipAllowlist' => $p->ip_allowlist, 'hourlyBackups' => $p->hourly_backups,
                'prioritySupport' => $p->priority_support, 'teams' => $teams[$p->id] ?? 0,
                'priceMonthly' => $p->price_monthly, 'stripePriceId' => $p->stripe_price_id,
                'priceYearly' => $p->price_yearly, 'yearlyStripePriceId' => $p->yearly_stripe_price_id,
                'priceLifetime' => $p->price_lifetime, 'lifetimeStripePriceId' => $p->lifetime_stripe_price_id,
                'trialDays' => $p->trial_days,
                // null: follows the platform default below.
                'trialRequiresCard' => $p->trial_requires_card,
                'trialRequiresCardEffective' => $p->trialRequiresCard(),
                'buildBoost' => $p->build_boost, 'buildBoostFreeMinutes' => $p->build_boost_free_minutes,
                'isActive' => $p->is_active, 'available' => $p->purchasable(), 'availableYearly' => $p->purchasable(Plan::YEAR),
                'availableLifetime' => $p->purchasable(Plan::LIFETIME),
            ])->values()->all(),
            'settings' => [
                'graceDays' => (int) $settings->get(PlatformSettingKey::BillingGraceDays),
                'deleteAfterDays' => (int) $settings->get(PlatformSettingKey::BillingDeleteAfterDays),
                'thresholdDollars' => number_format((int) $settings->get(PlatformSettingKey::BillingThresholdCents) / 100, 2, '.', ''),
            ],
            'trialSettings' => [
                'requiresCard' => (bool) $settings->get(PlatformSettingKey::BillingTrialRequiresCard),
            ],
            'usagePriceProblem' => app(BillingGateway::class)->usagePriceProblem(),
            'managed' => ManagedServerPlanController::props(),
        ]);
    }

    public function update(Request $request, Plan $plan, AuditLogger $audit): RedirectResponse
    {
        $limit = ['nullable', 'integer', 'min:0', 'max:1000000'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'max_servers' => $limit, 'max_apps' => $limit, 'max_deploys_per_month' => $limit, 'max_members' => $limit,
            'price_monthly' => ['nullable', 'decimal:0,2', 'min:0', 'max:100000'],
            'stripe_price_id' => ['nullable', 'string', 'regex:/^price_[A-Za-z0-9_]{1,90}$/'],
            'is_active' => ['required', 'boolean'],
            // Quotas and features added on 2026-11-30: a request that leaves one out keeps its value.
            'max_databases' => ['sometimes', ...$limit], 'max_domains' => ['sometimes', ...$limit],
            'max_backup_schedules' => ['sometimes', ...$limit], 'max_api_tokens' => ['sometimes', ...$limit],
            'max_backup_retention_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'api_requests_per_minute' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'api_access' => ['sometimes', 'boolean'], 'ip_allowlist' => ['sometimes', 'boolean'], 'hourly_backups' => ['sometimes', 'boolean'],
            'priority_support' => ['sometimes', 'boolean'],
            // Trials and yearly billing, added on 2026-12-02.
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            // Free trials without a card, added on 2026-12-12: null follows the platform default.
            'trial_requires_card' => ['sometimes', 'nullable', 'boolean'],
            'price_yearly' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:1000000'],
            'yearly_stripe_price_id' => ['sometimes', 'nullable', 'string', 'regex:/^price_[A-Za-z0-9_]{1,90}$/', 'different:stripe_price_id'],
            // Lifetime plans, added on 2026-12-02: a one-time Stripe price.
            'price_lifetime' => ['sometimes', 'nullable', 'decimal:0,2', 'min:0', 'max:10000000'],
            'lifetime_stripe_price_id' => ['sometimes', 'nullable', 'string', 'regex:/^price_[A-Za-z0-9_]{1,90}$/', 'different:stripe_price_id', 'different:yearly_stripe_price_id'],
            // Build boost, added on 2026-12-09.
            'build_boost' => ['sometimes', 'boolean'],
            'build_boost_free_minutes' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ], [
            'stripe_price_id.regex' => 'Use a Stripe price ID, like price_1Abc….',
            'yearly_stripe_price_id.regex' => 'Use a Stripe price ID, like price_1Abc….',
            'yearly_stripe_price_id.different' => 'The yearly price must be its own Stripe price, billed every year.',
            'lifetime_stripe_price_id.regex' => 'Use a Stripe price ID, like price_1Abc….',
            'lifetime_stripe_price_id.different' => 'The lifetime price must be its own one-time Stripe price.',
        ]);

        if ($plan->slug === Plan::FREE && ! $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => 'Free is where teams without a subscription land; it stays active.']);
        }

        $previousPrice = $plan->stripe_price_id;
        $previousYearlyPrice = $plan->yearly_stripe_price_id;
        $plan->fill([
            'name' => $data['name'],
            'max_servers' => $data['max_servers'] ?? null,
            'max_apps' => $data['max_apps'] ?? null,
            'max_deploys_per_month' => $data['max_deploys_per_month'] ?? null,
            'max_members' => $data['max_members'] ?? null,
            'price_monthly' => $data['price_monthly'] ?? null,
            'stripe_price_id' => $data['stripe_price_id'] ?? null,
            'is_active' => (bool) $data['is_active'],
            ...Arr::only($data, self::OPTIONAL),
        ])->save();
        $plan->rememberOldPrice($previousPrice, Plan::MONTH);
        $plan->rememberOldPrice($previousYearlyPrice, Plan::YEAR);

        $audit->recordPlatform('billing.plan_edited', $plan, $plan->getChanges());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$plan->name} saved."]);

        return back();
    }

    public function settings(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'grace_days' => ['required', 'integer', 'min:1', 'max:60'],
            'delete_after_days' => ['required', 'integer', 'min:1', 'max:180'],
            'threshold_dollars' => ['required', 'decimal:0,2', 'min:1', 'max:100000'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $settings->set(PlatformSettingKey::BillingGraceDays, (int) $data['grace_days'], $user);
        $settings->set(PlatformSettingKey::BillingDeleteAfterDays, (int) $data['delete_after_days'], $user);
        $settings->set(PlatformSettingKey::BillingThresholdCents, (int) round((float) $data['threshold_dollars'] * 100), $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Billing settings saved.']);

        return back();
    }

    /** Free-trial defaults; each plan sets its own trial length and may override these. */
    public function trialSettings(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $data = $request->validate(['trial_requires_card' => ['required', 'boolean']]);

        /** @var User $user */
        $user = $request->user();
        $settings->set(PlatformSettingKey::BillingTrialRequiresCard, (bool) $data['trial_requires_card'], $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Trial settings saved.']);

        return back();
    }
}

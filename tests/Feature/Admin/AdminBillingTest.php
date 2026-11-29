<?php

declare(strict_types=1);

use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    ProviderSize::query()->updateOrCreate(['provider_type' => ProviderType::Fake, 'slug' => 'small'], [
        'name' => 'Small', 'cpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 25, 'price_hourly' => '0.00700', 'price_monthly' => '5.00', 'currency' => 'USD', 'regions' => ['fake-1'], 'available' => true,
    ]);
});

it('keeps billing admin pages for super admins only', function () {
    $user = User::factory()->withPersonalTeam()->create();

    foreach (['/admin/plans', '/admin/markup', '/admin/revenue'] as $url) {
        $this->actingAs($user)->get($url)->assertForbidden();
    }
    $this->actingAs($user)->post('/admin/markup', ['scope' => 'global', 'type' => 'percent', 'value' => '10'])->assertForbidden();
});

it('edits a plan: limits, price, Stripe price and active', function () {
    $pro = Plan::query()->where('slug', 'pro')->firstOrFail();

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", [
        'name' => 'Pro', 'max_servers' => 20, 'max_apps' => null, 'max_deploys_per_month' => 6000, 'max_members' => 12,
        'price_monthly' => '29.00', 'stripe_price_id' => 'price_pro_live', 'is_active' => true,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($pro->fresh()->only(['max_servers', 'max_apps', 'max_deploys_per_month', 'max_members', 'price_monthly', 'stripe_price_id']))
        ->toBe(['max_servers' => 20, 'max_apps' => null, 'max_deploys_per_month' => 6000, 'max_members' => 12, 'price_monthly' => '29.00', 'stripe_price_id' => 'price_pro_live']);

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'max_servers' => -1, 'stripe_price_id' => 'not a price', 'is_active' => true])
        ->assertSessionHasErrors(['max_servers', 'stripe_price_id']);
});

it('never deactivates the Free plan', function () {
    $free = Plan::query()->where('slug', 'free')->firstOrFail();

    $this->actingAs($this->admin)->put("/admin/plans/{$free->ulid}", ['name' => 'Free', 'max_servers' => 1, 'is_active' => false])
        ->assertSessionHasErrors(['is_active' => 'Free is where teams without a subscription land; it stays active.']);
});

it('saves the unpaid-invoice durations and the early-charge threshold', function () {
    $this->actingAs($this->admin)->put('/admin/plans/settings', ['grace_days' => 10, 'delete_after_days' => 30, 'threshold_dollars' => '250'])
        ->assertSessionHasNoErrors();

    $settings = app(PlatformSettings::class);
    expect($settings->get(PlatformSettingKey::BillingGraceDays))->toBe(10)
        ->and($settings->get(PlatformSettingKey::BillingDeleteAfterDays))->toBe(30)
        ->and($settings->get(PlatformSettingKey::BillingThresholdCents))->toBe(25000);
});

it('creates and removes markup rules and previews customer prices for every size', function () {
    $this->actingAs($this->admin)->post('/admin/markup', ['scope' => 'global', 'type' => 'percent', 'value' => '20'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post('/admin/markup', ['scope' => 'provider_size', 'provider_type' => 'fake', 'size_slug' => 'small', 'type' => 'fixed', 'value' => '3'])->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->get('/admin/markup')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/markup')
        ->has('rules', 2)
        ->where('preview.0', [
            'provider' => 'Fake (local only)',
            'size' => 'Small',
            'cost' => '5.00',
            'rule' => 'Fake (local only) Small: +$3.00',
            'price' => '8.00',
            'hourly' => '0.01096',
            'margin' => '3.00',
            'marginPercent' => '60.0',
        ]));

    $this->actingAs($this->admin)->post('/admin/markup', ['scope' => 'global', 'type' => 'percent', 'value' => '30'])
        ->assertSessionHasErrors(['scope' => 'There is already a rule for this scope. Edit that one instead.']);
    $this->actingAs($this->admin)->post('/admin/markup', ['scope' => 'provider_size', 'provider_type' => 'fake', 'type' => 'fixed', 'value' => '3'])
        ->assertSessionHasErrors('size_slug');

    $rule = MarkupRule::query()->where('scope', 'provider_size')->sole();
    $this->actingAs($this->admin)->put("/admin/markup/{$rule->ulid}", ['type' => 'percent', 'value' => '50'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    expect($rule->fresh()->only(['type', 'value']))->toBe(['type' => 'percent', 'value' => '50.00']);

    $this->actingAs($this->admin)->delete("/admin/markup/{$rule->ulid}")->assertRedirect();
    expect(MarkupRule::query()->count())->toBe(1);
});

it('shows this month revenue, provider cost and margin from Upentra records', function () {
    Date::setTestNow('2026-11-23 12:00:00');
    Plan::query()->where('slug', 'pro')->update(['stripe_price_id' => 'price_pro', 'price_monthly' => '29.00']);
    $team = onPlan(Team::factory()->create(), 'price_pro');
    $server = Server::factory()->create(['team_id' => $team->id, 'mode' => ServerMode::Managed]);
    $server->forceFill(['hourly_cost' => '0.00700', 'monthly_cost' => '5.00', 'hourly_price' => '0.00822', 'monthly_cap' => '6.00'])->save();
    foreach (range(0, 9) as $h) {
        UsageRecord::withoutTeamScope()->create(['team_id' => $team->id, 'server_id' => $server->id, 'kind' => 'managed_hour', 'period' => '2026-11', 'hour_at' => Date::parse('2026-11-23 00:00:00')->addHours($h), 'quantity' => 1, 'amount' => 822]);
    }

    $this->actingAs($this->admin)->get('/admin/revenue')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/revenue')
        ->where('revenue', ['subscriptions' => '29.00', 'managed' => '0.08', 'providerCost' => '0.07', 'margin' => '0.01', 'activeSubscriptions' => 1, 'managedServers' => 1]));
});

it('keeps subscribers on a plan after the admin moves it to a new Stripe price', function () {
    $pro = Plan::query()->where('slug', 'pro')->firstOrFail();
    $pro->forceFill(['stripe_price_id' => 'price_pro_old'])->save();
    $team = onPlan(Team::factory()->create(), 'price_pro_old');

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'max_servers' => 15, 'stripe_price_id' => 'price_pro_new', 'is_active' => true])
        ->assertSessionHasNoErrors();

    expect(TeamPlan::for($team->fresh())->slug)->toBe('pro');
});

it('tells the admin what is wrong with the Stripe usage price', function () {
    $fake = FakeBillingGateway::install();
    $fake->usagePriceProblem = 'The usage price must cost 0.001 cents per unit.';

    $this->actingAs($this->admin)->get('/admin/plans')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('usagePriceProblem', 'The usage price must cost 0.001 cents per unit.'));
});

it('edits a plan quotas and feature switches', function () {
    $pro = Plan::query()->where('slug', 'pro')->firstOrFail();

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", [
        'name' => 'Pro', 'max_servers' => 15, 'max_apps' => null, 'max_deploys_per_month' => 5000, 'max_members' => 10, 'is_active' => true,
        'max_databases' => 60, 'max_domains' => null, 'max_backup_schedules' => 30, 'max_backup_retention_days' => 60, 'max_api_tokens' => 12,
        'api_requests_per_minute' => 150, 'api_access' => true, 'ip_allowlist' => false, 'hourly_backups' => true,
    ])->assertSessionHasNoErrors();

    expect($pro->fresh()->only(['max_databases', 'max_domains', 'max_backup_schedules', 'max_backup_retention_days', 'max_api_tokens', 'api_requests_per_minute', 'api_access', 'ip_allowlist', 'hourly_backups']))
        ->toBe(['max_databases' => 60, 'max_domains' => null, 'max_backup_schedules' => 30, 'max_backup_retention_days' => 60, 'max_api_tokens' => 12, 'api_requests_per_minute' => 150, 'api_access' => true, 'ip_allowlist' => false, 'hourly_backups' => true]);

    $this->actingAs($this->admin)->get('/admin/plans')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('plans.2.maxDatabases', 60)->where('plans.2.ipAllowlist', false));

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'is_active' => true, 'api_requests_per_minute' => 0, 'max_backup_retention_days' => 9999])
        ->assertSessionHasErrors(['api_requests_per_minute', 'max_backup_retention_days']);
});

it('leaves quotas and features a request leaves out unchanged', function () {
    $pro = Plan::query()->where('slug', 'pro')->firstOrFail();

    $this->actingAs($this->admin)->put("/admin/plans/{$pro->ulid}", ['name' => 'Pro', 'max_servers' => 15, 'is_active' => true])->assertSessionHasNoErrors();

    expect($pro->fresh()->only(['max_databases', 'ip_allowlist', 'api_requests_per_minute']))->toBe(['max_databases' => 50, 'ip_allowlist' => true, 'api_requests_per_minute' => 120]);
});

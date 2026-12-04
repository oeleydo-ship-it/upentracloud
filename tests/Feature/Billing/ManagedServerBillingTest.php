<?php

declare(strict_types=1);

use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Jobs\AccrueManagedUsage;
use App\Domains\Billing\Jobs\EnforceDunning;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Models\UsageRecord;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Actions\CreateServer;
use App\Domains\Servers\Actions\DeleteServer;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Bus::fake();
    Notification::fake();
    $this->billing = FakeBillingGateway::install();
    $this->billing->paymentMethod = false; // a Free team: no plan subscription, no usage item
    config(['billing.metered_price_id' => 'price_usage', 'cashier.webhook.secret' => 'whsec_test']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_free'])->save();
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'Platform fake', 'credentials' => ['token' => 't']]);
    ProviderRegion::query()->updateOrCreate(['provider_type' => ProviderType::Fake, 'slug' => 'fake-1'], ['name' => 'Fake 1', 'available' => true]);
    foreach (['small' => '5.00', 'large' => '20.00'] as $slug => $cost) {
        ProviderSize::query()->updateOrCreate(['provider_type' => ProviderType::Fake, 'slug' => $slug], [
            'name' => ucfirst($slug), 'cpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 25, 'price_hourly' => '0.00700', 'price_monthly' => $cost,
            'currency' => 'USD', 'regions' => ['fake-1'], 'available' => true,
        ]);
    }
    $this->plan = ManagedServerPlan::query()->create([
        'name' => 'Basic', 'provider_type' => 'fake', 'size_slug' => 'small', 'price_monthly' => '12.00', 'stripe_price_id' => 'price_basic', 'is_active' => true,
    ]);
});

function monthlyServer(Team $team, User $by, string $size = 'small'): Server
{
    return app(CreateServer::class)->handle($team, $by, ServerMode::Managed, ['name' => 'web-'.uniqid(), 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => $size]);
}

/** Posts a webhook signed the way Stripe signs them. */
function signedStripeWebhook(array $payload)
{
    $body = json_encode($payload);
    $time = time();

    return test()->call('POST', '/webhooks/stripe', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", 'whsec_test'), 'CONTENT_TYPE' => 'application/json',
    ], $body);
}

function serverSubscriptionEvent(Server $server, string $status = 'active', string $type = 'customer.subscription.created'): array
{
    return ['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => [
        'id' => 'sub_'.$server->ulid, 'customer' => 'cus_free', 'status' => $status, 'billing_thresholds' => null,
        'metadata' => ['type' => $server->subscriptionType(), 'name' => $server->subscriptionType(), 'upentra_server' => $server->ulid],
        'items' => ['data' => [['id' => 'si_'.uniqid(), 'price' => ['id' => 'price_basic', 'product' => 'prod_basic'], 'quantity' => 1]]],
    ]]];
}

/** The server's own subscription, as Cashier keeps it once Stripe reports it. */
function paidFor(Server $server, string $status = 'active'): Server
{
    $team = Team::query()->findOrFail($server->team_id);
    $subscription = $team->subscriptions()->create(['type' => $server->subscriptionType(), 'stripe_id' => 'sub_'.$server->ulid, 'stripe_status' => $status, 'stripe_price' => 'price_basic', 'quantity' => 1,
        'ends_at' => $status === 'canceled' ? now()->subMinute() : null]);
    $subscription->items()->create(['stripe_id' => 'si_'.uniqid(), 'stripe_product' => 'prod_basic', 'stripe_price' => 'price_basic', 'quantity' => 1]);
    $server->forceFill(['payment_pending_at' => null])->save();

    return $server->fresh();
}

it('lets a team on Free buy a managed server, paid for at checkout before it is created', function () {
    $server = monthlyServer($this->team, $this->owner);

    expect($server->status)->toBe(ServerStatus::Pending)
        ->and($server->awaitingPayment())->toBeTrue()
        ->and($server->managed_plan_id)->toBe($this->plan->id)
        ->and($server->monthly_cap)->toBe('12.00')
        ->and($server->hourly_price)->toBeNull();
    Bus::assertNothingDispatched();
});

it('sends the browser to Stripe Checkout for the new server', function () {
    $this->actingAs($this->owner)->post('/servers', [
        'mode' => 'managed', 'name' => 'web-1', 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => 'small',
    ])->assertRedirect('https://checkout.stripe.test/server/'.Server::withoutTeamScope()->sole()->ulid);

    expect($this->billing->serverCheckouts)->toBe([[
        'team' => $this->team->id, 'server' => Server::withoutTeamScope()->sole()->ulid, 'plan' => $this->plan->ulid,
    ]]);
});

it('offers checkout again for a server whose payment did not go through, and only then', function () {
    $server = monthlyServer($this->team, $this->owner);

    $this->actingAs($this->owner)->post("/servers/{$server->ulid}/checkout")->assertRedirect('https://checkout.stripe.test/server/'.$server->ulid);

    paidFor($server);
    $this->actingAs($this->owner)->post("/servers/{$server->ulid}/checkout")->assertSessionHasErrors(['server' => 'This server is already paid for.']);
});

it('starts creating the server once its subscription is paid, once', function () {
    $server = monthlyServer($this->team, $this->owner);

    signedStripeWebhook(serverSubscriptionEvent($server))->assertOk();
    signedStripeWebhook(serverSubscriptionEvent($server, 'active', 'customer.subscription.updated'))->assertOk();

    $server->refresh();
    expect($server->awaitingPayment())->toBeFalse()
        ->and($this->team->fresh()->subscription($server->subscriptionType())?->valid())->toBeTrue()
        // The plan subscription's handling never touches a server's own subscription.
        ->and($this->billing->cancelled)->toBe([])
        ->and($this->billing->thresholds)->toBe([])
        ->and($this->billing->usageItemsAdded)->toBe([]);
    Bus::assertChained(ProvisioningPipeline::STEPS);
});

it('does not start the server while its first payment is incomplete', function () {
    $server = monthlyServer($this->team, $this->owner);

    signedStripeWebhook(serverSubscriptionEvent($server, 'incomplete'))->assertOk();

    expect($server->fresh()->awaitingPayment())->toBeTrue();
    Bus::assertNothingDispatched();
});

it('refuses sizes that are not sold as managed servers, or not for sale yet', function () {
    expect(fn () => monthlyServer($this->team, $this->owner, 'large'))
        ->toThrow(ValidationException::class, "That size isn't sold as a managed server.");

    ManagedServerPlan::query()->create(['name' => 'Big', 'provider_type' => 'fake', 'size_slug' => 'large', 'price_monthly' => '30.00', 'is_active' => true]);
    expect(fn () => monthlyServer($this->team, $this->owner, 'large'))
        ->toThrow(ValidationException::class, "That size can't be bought right now.");

    $this->plan->update(['is_active' => false]);
    expect(fn () => monthlyServer($this->team, $this->owner))
        ->toThrow(ValidationException::class, "That size isn't sold as a managed server.");
});

it('keeps the price a server was bought at', function () {
    $server = monthlyServer($this->team, $this->owner);
    $this->plan->update(['price_monthly' => '15.00']);

    expect($server->fresh()->monthly_cap)->toBe('12.00');
});

it('refuses new managed servers while an invoice is unpaid', function () {
    $this->team->forceFill(['dunning_step' => 'grace', 'past_due_since' => now()])->save();

    expect(fn () => monthlyServer($this->team->fresh(), $this->owner))
        ->toThrow(ValidationException::class, 'Pay the overdue invoice in Billing before creating managed servers.');
});

it('creates the server at once when the platform does not take payment', function () {
    app(PlatformSettings::class)->set(PlatformSettingKey::BillingRequirePaymentForManaged, false, $this->owner);

    $server = monthlyServer($this->team, $this->owner);

    expect($server->awaitingPayment())->toBeFalse()->and($server->monthly_cap)->toBe('12.00');
    Bus::assertChained(ProvisioningPipeline::STEPS);
});

it('counts only own-provider and BYO servers against the platform plan', function () {
    Plan::query()->where('slug', 'free')->update(['max_servers' => 1]);
    monthlyServer($this->team, $this->owner);
    monthlyServer($this->team, $this->owner);

    $byo = app(CreateServer::class)->handle($this->team, $this->owner, ServerMode::Byo, ['name' => 'box', 'ipv4' => '198.51.100.9']);

    expect($byo->exists)->toBeTrue()
        ->and(fn () => app(CreateServer::class)->handle($this->team, $this->owner, ServerMode::Byo, ['name' => 'box-2', 'ipv4' => '198.51.100.10']))
        ->toThrow(ValidationException::class, 'Your Free plan includes 1 own or connected server. Upgrade to add more.');
});

it('cancels the subscription with a prorated credit when the server is deleted', function () {
    $server = paidFor(monthlyServer($this->team, $this->owner));

    app(DeleteServer::class)->handle($server);

    expect($this->billing->serverCancellations)->toBe([$server->ulid])
        ->and($this->team->fresh()->subscription($server->subscriptionType())?->valid())->toBeFalse()
        ->and(Server::withoutTeamScope()->withTrashed()->find($server->id)?->status)->toBe(ServerStatus::Deleted);
});

it('keeps the server when its billing cannot be stopped', function () {
    $server = paidFor(monthlyServer($this->team, $this->owner));
    $this->billing->cancelFails = true;

    expect(fn () => app(DeleteServer::class)->handle($server))
        ->toThrow(ValidationException::class, "Couldn't stop this server's billing just now");
    expect($server->fresh()->status)->toBe(ServerStatus::Pending);
});

it('deletes an unpaid server without touching Stripe', function () {
    $server = monthlyServer($this->team, $this->owner);

    app(DeleteServer::class)->handle($server);

    expect($this->billing->serverCancellations)->toBe([])
        ->and(Server::withoutTeamScope()->withTrashed()->find($server->id)?->status)->toBe(ServerStatus::Deleted);
});

it('never meters monthly servers by the hour', function () {
    $server = paidFor(monthlyServer($this->team, $this->owner));
    $server->forceFill(['provider_server_id' => 'fake-1', 'created_at' => '2026-12-01 00:00:00'])->save();

    (new AccrueManagedUsage)->handle(Date::parse('2026-12-04 10:00:00'));

    expect(UsageRecord::withoutTeamScope()->count())->toBe(0);
});

it('leaves paid monthly servers of a team without a plan subscription alone', function () {
    $server = paidFor(monthlyServer($this->team, $this->owner));
    $server->forceFill(['status' => ServerStatus::Ready])->save();

    (new EnforceDunning)->handle();

    expect($this->team->fresh()->dunning_step)->toBeNull();
});

it('starts dunning when a monthly server runs on after its own subscription ended', function () {
    $server = paidFor(monthlyServer($this->team, $this->owner), 'canceled');
    $server->forceFill(['status' => ServerStatus::Ready])->save();

    (new EnforceDunning)->handle();

    expect($this->team->fresh()->dunning_step)->toBe('grace')
        ->and($this->team->fresh()->dunning_reason)->toBe('no_subscription');
});

it('still bills older managed servers by the hour on the plan subscription', function () {
    Server::factory()->ready()->create([
        'team_id' => $this->team->id, 'mode' => ServerMode::Managed, 'provider_server_id' => 'fake-9', 'hourly_price' => '0.01000', 'monthly_cap' => '7.30',
    ]);

    (new EnforceDunning)->handle();

    expect($this->team->fresh()->dunning_reason)->toBe('no_subscription');
});

it('shows managed sizes at their monthly price and lets a Free team buy them', function () {
    config(['cashier.secret' => 'sk_test_configured']);
    $this->actingAs($this->owner)->get('/servers/create')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('catalog.fake.sizes.0.slug', 'small')
        ->where('catalog.fake.sizes.0.managedPriceMonthly', '12.00')
        ->where('catalog.fake.sizes.0.managedPlan', 'Basic')
        ->where('catalog.fake.sizes.1.managedPriceMonthly', null)
        ->where('billingGate.canProvision', true));
});

it('lists the team managed servers and their monthly price on the billing page', function () {
    $paid = paidFor(monthlyServer($this->team, $this->owner));
    $waiting = monthlyServer($this->team, $this->owner);

    $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('managedServers', 2)
        ->where('managedServers', fn ($rows) => collect($rows)->mapWithKeys(fn ($r) => [$r['ulid'] => [$r['status'], $r['priceMonthly'], $r['plan']]])->sortKeys()->all()
            === collect([$paid->ulid => ['active', '12.00', 'Basic'], $waiting->ulid => ['awaiting_payment', '12.00', 'Basic']])->sortKeys()->all()));
});

it('lets the super admin sell sizes as managed plans', function () {
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)->post('/admin/managed-plans', [
        'name' => 'Pro', 'provider_type' => 'fake', 'size_slug' => 'large', 'price_monthly' => '29.00', 'stripe_price_id' => 'price_pro_server', 'is_active' => true,
    ])->assertSessionHasNoErrors();

    $plan = ManagedServerPlan::query()->where('size_slug', 'large')->sole();
    expect($plan->price_monthly)->toBe('29.00')->and($plan->purchasable())->toBeTrue();

    $this->actingAs($admin)->post('/admin/managed-plans', [
        'name' => 'Again', 'provider_type' => 'fake', 'size_slug' => 'large', 'price_monthly' => '30.00', 'is_active' => true,
    ])->assertSessionHasErrors(['size_slug' => 'That size already has a managed plan.']);

    $this->actingAs($admin)->put("/admin/managed-plans/{$plan->ulid}", [
        'name' => 'Pro', 'price_monthly' => '31.00', 'stripe_price_id' => 'price_pro_2', 'is_active' => false,
    ])->assertSessionHasNoErrors();
    expect($plan->fresh()->price_monthly)->toBe('31.00')->and($plan->fresh()->is_active)->toBeFalse();

    $this->actingAs($admin)->get('/admin/plans')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('managed.plans', 2)->has('managed.sizes', 2));
});

it('keeps managed plans that servers were bought on', function () {
    $admin = User::factory()->superAdmin()->create();
    monthlyServer($this->team, $this->owner);

    $this->actingAs($admin)->delete("/admin/managed-plans/{$this->plan->ulid}")
        ->assertSessionHasErrors(['plan' => "Servers were bought on Basic, so it can't be deleted. Turn it off to stop selling it."]);

    $unused = ManagedServerPlan::query()->create(['name' => 'Big', 'provider_type' => 'fake', 'size_slug' => 'large', 'price_monthly' => '30.00', 'is_active' => true]);
    $this->actingAs($admin)->delete("/admin/managed-plans/{$unused->ulid}")->assertSessionHasNoErrors();
    expect(ManagedServerPlan::query()->count())->toBe(1);
});

it('keeps Free teams with a server subscription eligible for a plan trial', function () {
    Plan::query()->where('slug', 'pro')->update(['stripe_price_id' => 'price_pro', 'trial_days' => 14]);
    paidFor(monthlyServer($this->team, $this->owner));

    $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('plans', fn ($plans) => collect($plans)->firstWhere('slug', 'pro')['trialOffered'] === true));
});

<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Billing\Events\InvoicePaid;
use App\Domains\Billing\Events\PaymentFailed;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->billing = FakeBillingGateway::install();
    config(['billing.metered_price_id' => 'price_usage', 'cashier.webhook.secret' => 'whsec_test']);
    Plan::query()->where('slug', 'free')->update(['stripe_price_id' => 'price_free']);
    Plan::query()->where('slug', 'pro')->update(['stripe_price_id' => 'price_pro', 'price_monthly' => '29.00']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_known'])->save();
});

function teamUser(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user;
}

/** Posts a webhook signed the way Stripe signs them. */
function stripeWebhook(array $payload, ?string $secret = 'whsec_test')
{
    $body = json_encode($payload);
    $time = time();
    $signature = $secret === null ? 't=1,v1=forged' : "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);

    return test()->call('POST', '/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
}

it('sends an owner without a subscription to checkout for the chosen plan', function () {
    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro'])
        ->assertRedirect('https://checkout.stripe.test/pro');

    expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro']]);
});

it('refuses plans that have no Stripe price yet', function () {
    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'starter'])
        ->assertSessionHasErrors(['plan' => "This plan isn't available yet."]);

    expect($this->billing->checkouts)->toBe([]);
});

it('swaps the plan of an existing subscription instead of a new checkout', function () {
    onPlan($this->team, 'price_free');

    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/plan", ['plan' => 'pro'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($this->billing->swaps)->toBe([['team' => $this->team->id, 'plan' => 'pro']])
        ->and(AuditLog::query()->where('action', 'billing.plan_changed')->exists())->toBeTrue();
});

it('opens the billing portal for owners', function () {
    $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing/portal")->assertRedirect('https://billing.stripe.test/portal');
});

it('lets only owners pay, and hides other teams billing', function () {
    foreach ([TeamRole::Admin, TeamRole::Developer, TeamRole::Viewer] as $role) {
        $user = teamUser($this->team, $role);
        $this->actingAs($user)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro'])->assertForbidden();
        $this->actingAs($user)->post("/teams/{$this->team->ulid}/billing/plan", ['plan' => 'pro'])->assertForbidden();
        $this->actingAs($user)->get("/teams/{$this->team->ulid}/billing/portal")->assertForbidden();
    }

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->get("/teams/{$this->team->ulid}/billing")->assertNotFound();
});

it('shows every member the plan and usage but payment controls only to owners', function () {
    $viewer = teamUser($this->team, TeamRole::Viewer);

    $this->actingAs($viewer)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('teams/billing')
        ->where('plan.slug', 'free')
        ->where('can.manageBilling', false)
        ->has('plans', 4)
        ->has('usage'));
});

it('sends a shortcut to the current team billing page', function () {
    $this->actingAs($this->owner)->get('/billing')->assertRedirect("/teams/{$this->team->ulid}/billing");
});

it('rejects webhooks without a valid Stripe signature', function () {
    stripeWebhook(['type' => 'invoice.paid', 'data' => ['object' => ['customer' => 'cus_known']]], secret: null)->assertForbidden();
});

it('raises payment events for known customers only, harmlessly on replay', function () {
    Event::fake([PaymentFailed::class, InvoicePaid::class]);

    stripeWebhook(['id' => 'evt_1', 'type' => 'invoice.payment_failed', 'data' => ['object' => ['customer' => 'cus_known']]])->assertOk();
    stripeWebhook(['id' => 'evt_2', 'type' => 'invoice.paid', 'data' => ['object' => ['customer' => 'cus_unknown']]])->assertOk();

    Event::assertDispatched(PaymentFailed::class, fn (PaymentFailed $e) => $e->teamId === $this->team->id);
    Event::assertNotDispatched(InvoicePaid::class);
});

it('sets the billing threshold when a subscription starts or changes, unless it is already right', function () {
    config(['billing.threshold_cents' => 5000]);
    $subscription = fn (?int $threshold) => ['id' => 'evt_'.uniqid(), 'type' => 'customer.subscription.created', 'data' => ['object' => [
        'id' => 'sub_1', 'customer' => 'cus_known', 'status' => 'active', 'metadata' => ['type' => 'default'],
        'billing_thresholds' => $threshold === null ? null : ['amount_gte' => $threshold],
        'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
    ]]];

    stripeWebhook($subscription(null))->assertOk();
    expect($this->billing->thresholds)->toBe([$this->team->id => 5000])
        ->and(Plan::query()->where('stripe_price_id', 'price_pro')->value('slug'))->toBe('pro')
        ->and($this->team->fresh()->subscription('default')?->stripe_id)->toBe('sub_1');

    $this->billing->thresholds = [];
    stripeWebhook($subscription(5000))->assertOk();
    expect($this->billing->thresholds)->toBe([]);
});

it('refuses every Stripe webhook when no webhook secret is configured, even unsigned ones', function () {
    config(['cashier.webhook.secret' => null]);
    Event::fake([PaymentFailed::class]);

    $this->call('POST', '/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json'],
        json_encode(['type' => 'invoice.payment_failed', 'data' => ['object' => ['customer' => 'cus_known']]]))
        ->assertForbidden();

    Event::assertNotDispatched(PaymentFailed::class);
});

it('cancels a second subscription at once so the team is never billed twice', function () {
    onPlan($this->team, 'price_free');
    $payload = ['id' => 'evt_dup', 'type' => 'customer.subscription.created', 'data' => ['object' => [
        'id' => 'sub_second', 'customer' => 'cus_known', 'status' => 'active', 'metadata' => ['type' => 'default'],
        'billing_thresholds' => null,
        'items' => ['data' => [['id' => 'si_x', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
    ]]];

    stripeWebhook($payload)->assertOk();

    expect($this->billing->cancelled)->toBe(['sub_second'])
        ->and($this->billing->thresholds)->toBe([])
        ->and(AuditLog::query()->where('action', 'billing.duplicate_subscription_cancelled')->exists())->toBeTrue();
});

it('sets the threshold on the subscription the webhook is about', function () {
    $payload = ['id' => 'evt_t', 'type' => 'customer.subscription.updated', 'data' => ['object' => [
        'id' => 'sub_named', 'customer' => 'cus_known', 'status' => 'active', 'billing_thresholds' => null,
        'items' => ['data' => [['id' => 'si_y', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1]]],
    ]]];

    stripeWebhook($payload)->assertOk();

    expect($this->billing->thresholdSubscriptions)->toBe(['sub_named']);
});

it('refuses checkout while the Stripe usage price is set up wrong', function () {
    $this->billing->usagePriceProblem = 'The usage price must cost 0.001 cents per unit.';

    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro'])
        ->assertSessionHasErrors(['plan' => "Billing isn't set up yet."]);

    expect($this->billing->checkouts)->toBe([]);
});

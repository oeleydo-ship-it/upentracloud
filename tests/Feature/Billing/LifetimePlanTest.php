<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Gateways\StripeGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/** Records Stripe API calls; answers with the first response whose key the URL contains. */
final class LifetimeStripeClient implements ClientInterface
{
    /** @var list<array{method: string, url: string, params: mixed}> */
    public array $requests = [];

    /** @var array<string, array<string, mixed>> */
    public array $responses = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = ['method' => strtolower((string) $method), 'url' => (string) $absUrl, 'params' => $params];

        foreach ($this->responses as $needle => $body) {
            if (str_contains((string) $absUrl, $needle)) {
                return [json_encode($body), 200, []];
            }
        }

        return [json_encode(['id' => 'obj_1', 'object' => 'unknown']), 200, []];
    }
}

beforeEach(function () {
    config(['billing.metered_price_id' => 'price_usage', 'cashier.webhook.secret' => 'whsec_test']);
    $this->pro = Plan::query()->where('slug', 'pro')->firstOrFail();
    $this->pro->forceFill(['stripe_price_id' => 'price_pro', 'price_monthly' => '29.00', 'price_lifetime' => '499.00', 'lifetime_stripe_price_id' => 'price_pro_life'])->save();
    Plan::query()->where('slug', 'business')->update(['stripe_price_id' => 'price_business', 'lifetime_stripe_price_id' => 'price_business_life']);
    Plan::query()->where('slug', 'starter')->update(['stripe_price_id' => 'price_starter']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_known'])->save();
});

/** A signed checkout.session.completed webhook for a lifetime purchase. */
function lifetimePaid(string $plan, string $paymentStatus = 'paid', string $type = 'checkout.session.completed')
{
    $body = json_encode(['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => [
        'id' => 'cs_life', 'object' => 'checkout.session', 'customer' => 'cus_known',
        'payment_status' => $paymentStatus, 'metadata' => ['upentra_lifetime_plan' => $plan],
    ]]]);
    $time = time();
    $signature = "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", 'whsec_test');

    return test()->call('POST', '/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
}

describe('admin', function () {
    it('sets the lifetime price and one-time Stripe price of a plan', function () {
        $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
        $starter = Plan::query()->where('slug', 'starter')->firstOrFail();

        $this->actingAs($admin)->put("/admin/plans/{$starter->ulid}", [
            'name' => 'Starter', 'stripe_price_id' => 'price_starter', 'is_active' => true,
            'price_lifetime' => '199', 'lifetime_stripe_price_id' => 'price_starter_life',
        ])->assertSessionHasNoErrors();

        expect($starter->fresh())->price_lifetime->toBe('199.00')->lifetime_stripe_price_id->toBe('price_starter_life');

        $this->actingAs($admin)->get('/admin/plans')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.1.priceLifetime', '199.00')
            ->where('plans.1.lifetimeStripePriceId', 'price_starter_life')
            ->where('plans.1.availableLifetime', true));

        $this->actingAs($admin)->put("/admin/plans/{$starter->ulid}", [
            'name' => 'Starter', 'stripe_price_id' => 'price_starter', 'is_active' => true, 'lifetime_stripe_price_id' => 'price_starter',
        ])->assertSessionHasErrors(['lifetime_stripe_price_id' => 'The lifetime price must be its own one-time Stripe price.']);
    });
});

describe('customer', function () {
    beforeEach(fn () => $this->billing = FakeBillingGateway::install());

    it('sends a team without a subscription to a checkout that also starts usage billing', function () {
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/lifetime", ['plan' => 'pro'])
            ->assertRedirect('https://checkout.stripe.test/lifetime/pro');

        expect($this->billing->lifetimeCheckouts)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'withUsage' => true]])
            ->and(AuditLog::query()->where('action', 'billing.lifetime_checkout_started')->exists())->toBeTrue();
    });

    it('sells a subscribed team the plan alone, keeping its subscription', function () {
        onPlan($this->team, 'price_pro');

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/lifetime", ['plan' => 'pro'])->assertRedirect();

        expect($this->billing->lifetimeCheckouts)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'withUsage' => false]]);
    });

    it('refuses plans without a lifetime price, and only owners may buy', function () {
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/lifetime", ['plan' => 'starter'])
            ->assertSessionHasErrors(['plan' => "This plan isn't available yet."]);

        $member = User::factory()->create();
        $this->team->members()->attach($member, ['role' => 'admin']);
        $this->actingAs($member)->post("/teams/{$this->team->ulid}/billing/lifetime", ['plan' => 'pro'])->assertForbidden();

        expect($this->billing->lifetimeCheckouts)->toBe([]);
    });

    it('gives the team the plan for good once Stripe reports the payment, once', function () {
        lifetimePaid('pro', 'unpaid')->assertOk();
        expect($this->team->fresh()->lifetime_plan_id)->toBeNull();

        lifetimePaid('pro', 'paid', 'checkout.session.async_payment_succeeded')->assertOk();
        lifetimePaid('pro')->assertOk();

        $team = $this->team->fresh();
        expect($team->lifetime_plan_id)->toBe($this->pro->id)
            ->and($team->lifetime_purchased_at)->not->toBeNull()
            ->and(TeamPlan::for($team)->slug)->toBe('pro')
            ->and(TeamPlan::interval($team))->toBe('lifetime')
            ->and(AuditLog::query()->where('action', 'billing.lifetime_purchased')->count())->toBe(1);
    });

    it('stops charging the subscription for the plan it now owns, keeping usage billing', function () {
        onPlan($this->team, 'price_pro');

        lifetimePaid('pro')->assertOk();

        expect($this->billing->droppedPlanItems)->toBe([$this->team->id]);
    });

    it('keeps a higher subscribed plan when a lower one is bought for life', function () {
        onPlan($this->team, 'price_business');

        lifetimePaid('pro')->assertOk();

        expect($this->billing->droppedPlanItems)->toBe([])
            ->and(TeamPlan::for($this->team->fresh())->slug)->toBe('business');
    });

    it('lets a lifetime team subscribe only to higher plans, or buy a higher one for life', function () {
        $this->team->forceFill(['lifetime_plan_id' => $this->pro->id, 'lifetime_purchased_at' => now()])->save();
        onPlan($this->team, 'price_usage');

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/plan", ['plan' => 'starter'])
            ->assertSessionHasErrors(['plan' => 'You own Pro for life. Choose a higher plan to pay more for it.']);
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/lifetime", ['plan' => 'pro'])
            ->assertSessionHasErrors(['plan' => 'You already own Pro for life.']);

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/plan", ['plan' => 'business'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/lifetime", ['plan' => 'business'])->assertRedirect();

        expect($this->billing->swaps)->toBe([['team' => $this->team->id, 'plan' => 'business']])
            ->and($this->billing->lifetimeCheckouts)->toBe([['team' => $this->team->id, 'plan' => 'business', 'withUsage' => false]]);
    });

    it('never lets a replayed lower purchase replace a higher lifetime plan', function () {
        $business = Plan::query()->where('slug', 'business')->firstOrFail();
        $this->team->forceFill(['lifetime_plan_id' => $business->id])->save();

        lifetimePaid('pro')->assertOk();

        expect($this->team->fresh()->lifetime_plan_id)->toBe($business->id);
    });

    it('shows the lifetime option and a lifetime plan on the billing page', function () {
        $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.2.priceLifetime', '499.00')
            ->where('plans.2.availableLifetime', true)
            ->where('interval', null));

        $this->team->forceFill(['lifetime_plan_id' => $this->pro->id, 'lifetime_purchased_at' => now()])->save();

        $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plan.slug', 'pro')
            ->where('interval', 'lifetime')
            ->where('subscribed', false)
            ->whereType('lifetimePurchasedAt', 'string'));
    });
});

describe('Stripe', function () {
    beforeEach(function () {
        config(['cashier.secret' => 'sk_test_x']);
        $this->stripe = new LifetimeStripeClient;
        $this->stripe->responses = ['checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/cs_1']];
        ApiRequestor::setHttpClient($this->stripe);
    });

    afterEach(fn () => ApiRequestor::setHttpClient(null));

    it('sells the plan once and starts usage billing in one subscription checkout', function () {
        $url = (new StripeGateway)->lifetimeCheckoutUrl($this->team, $this->pro, true, 'https://app.test/ok', 'https://app.test/back');

        $params = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post' && str_contains($r['url'], 'checkout/sessions'))['params'];
        expect($url)->toBe('https://checkout.stripe.com/c/cs_1')
            ->and($params['mode'])->toBe('subscription')
            ->and(collect($params['line_items'])->pluck('price')->all())->toBe(['price_usage', 'price_pro_life'])
            ->and($params['metadata'])->toBe(['upentra_lifetime_plan' => 'pro']);
    });

    it('sells the plan alone as a one-time payment to a subscribed team', function () {
        (new StripeGateway)->lifetimeCheckoutUrl($this->team, $this->pro, false, 'https://app.test/ok', 'https://app.test/back');

        $params = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post' && str_contains($r['url'], 'checkout/sessions'))['params'];
        expect($params['mode'])->toBe('payment')
            ->and(collect($params['line_items'])->pluck('price')->all())->toBe(['price_pro_life'])
            ->and($params['metadata'])->toBe(['upentra_lifetime_plan' => 'pro']);
    });

    it('leaves only the usage item when dropping the plan items', function () {
        onPlan($this->team, 'price_pro');
        $id = $this->team->subscription('default')->stripe_id;
        $this->stripe->responses = ["subscriptions/{$id}" => [
            'id' => $id, 'object' => 'subscription', 'status' => 'active', 'customer' => 'cus_known',
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_b', 'object' => 'subscription_item', 'price' => ['id' => 'price_usage', 'product' => 'prod_usage']],
            ]],
        ]];

        (new StripeGateway)->dropPlanItems($this->team);

        $update = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post' && str_contains($r['url'], "subscriptions/{$id}"));
        $kept = collect($update['params']['items'])->reject(fn ($i) => ($i['deleted'] ?? null) === 'true' || ($i['deleted'] ?? null) === true)->pluck('price')->filter()->values()->all();
        expect($kept)->toBe(['price_usage'])
            ->and($this->team->subscription('default')->fresh()->items()->pluck('stripe_price')->all())->toBe(['price_usage']);
    });
});

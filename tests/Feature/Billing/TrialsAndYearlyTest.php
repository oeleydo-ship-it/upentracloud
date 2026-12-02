<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Gateways\StripeGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\Revenue;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/** Records Stripe API calls; answers with the first response whose key the URL contains. */
final class TrialYearlyStripeClient implements ClientInterface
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

    /** @return list<array{method: string, url: string, params: mixed}> */
    public function posts(string $needle): array
    {
        return array_values(array_filter($this->requests, fn ($r) => $r['method'] === 'post' && str_contains($r['url'], $needle)));
    }
}

beforeEach(function () {
    config(['billing.metered_price_id' => 'price_usage', 'cashier.webhook.secret' => 'whsec_test']);
    $this->pro = Plan::query()->where('slug', 'pro')->firstOrFail();
    $this->pro->forceFill([
        'stripe_price_id' => 'price_pro', 'price_monthly' => '29.00',
        'yearly_stripe_price_id' => 'price_pro_year', 'price_yearly' => '290.00', 'trial_days' => 14,
    ])->save();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_known'])->save();
});

describe('admin', function () {
    beforeEach(fn () => $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create());

    it('sets the trial, yearly price and yearly Stripe price of a plan', function () {
        $starter = Plan::query()->where('slug', 'starter')->firstOrFail();

        $this->actingAs($this->admin)->put("/admin/plans/{$starter->ulid}", [
            'name' => 'Starter', 'max_servers' => 3, 'price_monthly' => '9', 'stripe_price_id' => 'price_starter', 'is_active' => true,
            'trial_days' => 7, 'price_yearly' => '90', 'yearly_stripe_price_id' => 'price_starter_year',
        ])->assertSessionHasNoErrors();

        expect($starter->fresh())->trial_days->toBe(7)->price_yearly->toBe('90.00')->yearly_stripe_price_id->toBe('price_starter_year');

        $this->actingAs($this->admin)->get('/admin/plans')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.1.slug', 'starter')
            ->where('plans.1.trialDays', 7)
            ->where('plans.1.priceYearly', '90.00')
            ->where('plans.1.yearlyStripePriceId', 'price_starter_year')
            ->where('plans.1.available', true)
            ->where('plans.1.availableYearly', true));
    });

    it('keeps the trial and yearly price when a request leaves them out', function () {
        $this->actingAs($this->admin)->put("/admin/plans/{$this->pro->ulid}", ['name' => 'Pro', 'stripe_price_id' => 'price_pro', 'is_active' => true])
            ->assertSessionHasNoErrors();

        expect($this->pro->fresh())->trial_days->toBe(14)->yearly_stripe_price_id->toBe('price_pro_year');
    });

    it('refuses a yearly price that is the monthly one, and impossible trials', function () {
        $this->actingAs($this->admin)->put("/admin/plans/{$this->pro->ulid}", [
            'name' => 'Pro', 'stripe_price_id' => 'price_pro', 'yearly_stripe_price_id' => 'price_pro', 'trial_days' => -1, 'is_active' => true,
        ])->assertSessionHasErrors(['yearly_stripe_price_id', 'trial_days']);
    });

    it('keeps yearly subscribers on the plan, billed yearly, after the yearly price is replaced', function () {
        $team = onPlan(Team::factory()->create(), 'price_pro_year');

        $this->actingAs($this->admin)->put("/admin/plans/{$this->pro->ulid}", [
            'name' => 'Pro', 'stripe_price_id' => 'price_pro', 'yearly_stripe_price_id' => 'price_pro_year_2', 'is_active' => true,
        ])->assertSessionHasNoErrors();

        expect(TeamPlan::for($team->fresh())->slug)->toBe('pro')
            ->and(TeamPlan::interval($team->fresh()))->toBe('year');
    });
});

describe('customer', function () {
    beforeEach(fn () => $this->billing = FakeBillingGateway::install());

    it('checks out yearly with the plan trial on a team first subscription', function () {
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro', 'interval' => 'year'])
            ->assertRedirect('https://checkout.stripe.test/pro');

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'interval' => 'year', 'trialDays' => 14]])
            ->and(AuditLog::query()->where('action', 'billing.checkout_started')->sole()->changes)->toMatchArray(['interval' => 'year', 'trial_days' => 14]);
    });

    it('checks out monthly by default, with the trial', function () {
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro']);

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'trialDays' => 14]]);
    });

    it('gives no second trial to a team that had a subscription before', function () {
        onPlan($this->team, 'price_pro', 'canceled');
        $this->team->subscriptions()->update(['ends_at' => now()->subDay()]);

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro'])->assertRedirect();

        expect($this->billing->checkouts)->toBe([['team' => $this->team->id, 'plan' => 'pro']]);
    });

    it('refuses yearly billing until the plan has a yearly Stripe price', function () {
        $this->pro->forceFill(['yearly_stripe_price_id' => null])->save();

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro', 'interval' => 'year'])
            ->assertSessionHasErrors(['plan' => "This plan isn't available yearly yet."]);

        expect($this->billing->checkouts)->toBe([]);
    });

    it('refuses unknown billing periods', function () {
        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/checkout", ['plan' => 'pro', 'interval' => 'week'])
            ->assertSessionHasErrors('interval');
    });

    it('switches a subscription between monthly and yearly', function () {
        onPlan($this->team, 'price_pro');

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/plan", ['plan' => 'pro', 'interval' => 'month'])->assertSessionHasNoErrors();
        expect($this->billing->swaps)->toBe([]);

        $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/billing/plan", ['plan' => 'pro', 'interval' => 'year'])
            ->assertSessionHasNoErrors();

        expect($this->billing->swaps)->toBe([['team' => $this->team->id, 'plan' => 'pro', 'interval' => 'year']])
            ->and(AuditLog::query()->where('action', 'billing.plan_changed')->sole()->changes)->toMatchArray(['from_interval' => 'month', 'to_interval' => 'year']);
    });

    it('shows the trial on offer, and the yearly price', function () {
        $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plans.2.slug', 'pro')
            ->where('plans.2.trialDays', 14)
            ->where('plans.2.trialOffered', true)
            ->where('plans.2.priceYearly', '290.00')
            ->where('plans.2.availableYearly', true)
            ->where('interval', null)
            ->where('trialEndsAt', null));
    });

    it('shows a running trial, its end, and the yearly billing period', function () {
        onPlan($this->team, 'price_pro_year', 'trialing');
        $this->team->subscription('default')->forceFill(['trial_ends_at' => now()->addDays(10)])->save();

        $this->actingAs($this->owner)->get("/teams/{$this->team->ulid}/billing")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('plan.slug', 'pro')
            ->where('subscribed', true)
            ->where('interval', 'year')
            ->where('trialEndsAt', fn (string $at) => str_starts_with($at, now()->addDays(10)->format('Y-m-d')))
            ->where('plans.2.trialOffered', false));
    });

    it('adds the usage item to a yearly subscription once Stripe reports it', function () {
        $payload = fn (string $status, string $type = 'customer.subscription.created') => ['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => [
            'id' => 'sub_year', 'customer' => 'cus_known', 'status' => $status, 'metadata' => ['type' => 'default'],
            'billing_thresholds' => null,
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_pro_year', 'product' => 'prod_pro'], 'quantity' => 1]]],
        ]]];

        stripeWebhook($payload('incomplete'))->assertOk();
        expect($this->billing->usageItemsAdded)->toBe([]);

        // Payment confirmed: Stripe updates the subscription.
        stripeWebhook($payload('trialing', 'customer.subscription.updated'))->assertOk();
        expect($this->billing->usageItemsAdded)->toBe(['sub_year'])
            ->and(TeamPlan::interval($this->team->fresh()))->toBe('year');
    });
});

it('counts a yearly subscription as a twelfth a month, and trials as nothing yet', function () {
    onPlan(Team::factory()->create(), 'price_pro_year');
    onPlan(Team::factory()->create(), 'price_pro');
    onPlan(Team::factory()->create(), 'price_pro', 'trialing');

    expect(app(Revenue::class)->thisMonth())->subscriptions->toBe('53.17')->activeSubscriptions->toBe(3);
});

describe('Stripe', function () {
    beforeEach(function () {
        config(['cashier.secret' => 'sk_test_x']);
        $this->stripe = new TrialYearlyStripeClient;
        ApiRequestor::setHttpClient($this->stripe);
    });

    afterEach(fn () => ApiRequestor::setHttpClient(null));

    it('checks out yearly with the yearly price alone, in flexible billing mode, with the trial', function () {
        $this->stripe->responses = ['checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/cs_1']];

        $url = (new StripeGateway)->checkoutUrl($this->team, $this->pro, Plan::YEAR, 14, 'https://app.test/ok', 'https://app.test/back');

        $params = $this->stripe->posts('checkout/sessions')[0]['params'];
        expect($url)->toBe('https://checkout.stripe.com/c/cs_1')
            ->and(collect($params['line_items'])->pluck('price')->all())->toBe(['price_pro_year'])
            ->and($params['subscription_data']['billing_mode'])->toBe(['type' => 'flexible'])
            ->and((int) $params['subscription_data']['trial_end'])->toBeGreaterThan(now()->addDays(13)->getTimestamp());
    });

    it('checks out monthly with the plan and usage prices, without a trial when none is due', function () {
        $this->stripe->responses = ['checkout/sessions' => ['id' => 'cs_2', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/cs_2']];

        (new StripeGateway)->checkoutUrl($this->team, $this->pro, Plan::MONTH, 0, 'https://app.test/ok', 'https://app.test/back');

        $params = $this->stripe->posts('checkout/sessions')[0]['params'];
        expect(collect($params['line_items'])->pluck('price')->all())->toBe(['price_pro', 'price_usage'])
            ->and($params['subscription_data'])->not->toHaveKey('trial_end');
    });

    it('moves a classic subscription to flexible billing before switching it to yearly', function () {
        onPlan($this->team, 'price_pro');
        $id = $this->team->subscription('default')->stripe_id;
        $this->stripe->responses = ["subscriptions/{$id}" => [
            'id' => $id, 'object' => 'subscription', 'status' => 'active', 'customer' => 'cus_known', 'trial_end' => null,
            'billing_mode' => ['type' => 'classic'],
            'items' => ['object' => 'list', 'data' => [
                ['id' => 'si_a', 'object' => 'subscription_item', 'price' => ['id' => 'price_pro_year', 'product' => 'prod_pro'], 'quantity' => 1],
                ['id' => 'si_b', 'object' => 'subscription_item', 'price' => ['id' => 'price_usage', 'product' => 'prod_usage']],
            ]],
        ]];

        (new StripeGateway)->swapPlan($this->team, $this->pro, Plan::YEAR);

        $posts = $this->stripe->posts("subscriptions/{$id}");
        expect($posts[0]['url'])->toEndWith("subscriptions/{$id}/migrate")
            ->and($posts[0]['params']['billing_mode'])->toBe(['type' => 'flexible'])
            ->and(collect($posts[1]['params']['items'])->pluck('price')->filter()->values()->all())->toBe(['price_pro_year', 'price_usage']);
    });

    it('adds the usage price, without a quantity, to a subscription that lacks it', function () {
        $subscription = $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_year', 'stripe_status' => 'trialing']);
        $subscription->items()->create(['stripe_id' => 'si_plan', 'stripe_product' => 'prod_pro', 'stripe_price' => 'price_pro_year', 'quantity' => 1]);
        $this->stripe->responses = [
            'subscription_items' => ['id' => 'si_usage', 'object' => 'subscription_item', 'price' => ['id' => 'price_usage', 'product' => 'prod_usage']],
            'prices/price_usage' => ['id' => 'price_usage', 'object' => 'price', 'recurring' => ['usage_type' => 'metered', 'interval' => 'month']],
            'subscriptions/sub_year' => ['id' => 'sub_year', 'object' => 'subscription', 'status' => 'trialing'],
        ];

        (new StripeGateway)->ensureUsageItem($this->team, 'sub_year');
        (new StripeGateway)->ensureUsageItem($this->team->fresh(), 'sub_year');

        $created = $this->stripe->posts('subscription_items');
        expect($created)->toHaveCount(1)
            ->and($created[0]['params'])->toMatchArray(['subscription' => 'sub_year', 'price' => 'price_usage'])
            ->and($created[0]['params'])->not->toHaveKey('quantity')
            ->and($subscription->fresh()->hasPrice('price_usage'))->toBeTrue();
    });
});

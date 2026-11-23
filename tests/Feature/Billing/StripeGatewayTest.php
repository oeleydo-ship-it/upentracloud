<?php

declare(strict_types=1);

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Gateways\StripeGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/** Records Stripe API calls instead of sending them. */
final class RecordingStripeClient implements ClientInterface
{
    /** @var list<array{method: string, url: string, params: mixed}> */
    public array $requests = [];

    /** @var array<string, array<string, mixed>> url substring => JSON response */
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
    config(['cashier.secret' => 'sk_test_x', 'billing.metered_price_id' => 'price_usage', 'billing.meter_event' => 'upentra_managed_usage']);
    $this->stripe = new RecordingStripeClient;
    ApiRequestor::setHttpClient($this->stripe);
    $owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($owner->current_team_id);
    $this->team->forceFill(['stripe_id' => 'cus_1'])->save();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('is used once a Stripe secret is configured', function () {
    app()->forgetInstance(BillingGateway::class);

    expect(app(BillingGateway::class))->toBeInstanceOf(StripeGateway::class);
});

it('reports usage in cents to the meter with the record ulid as identifier', function () {
    (new StripeGateway)->reportUsage($this->team, 42, '01JUSAGE');

    $call = collect($this->stripe->requests)->last();
    expect($call['url'])->toContain('/v2/billing/meter_events')
        ->and($call['params'])->toMatchArray(['event_name' => 'upentra_managed_usage', 'identifier' => '01JUSAGE'])
        ->and($call['params']['payload'])->toBe(['stripe_customer_id' => 'cus_1', 'value' => '42']);
});

it('keeps the usage item when swapping plans', function () {
    onPlan($this->team, 'price_free');
    $plan = Plan::query()->where('slug', 'pro')->firstOrFail();
    $plan->forceFill(['stripe_price_id' => 'price_pro'])->save();
    $subscriptionId = $this->team->subscription('default')->stripe_id;
    $this->stripe->responses = ["subscriptions/{$subscriptionId}" => [
        'id' => $subscriptionId, 'object' => 'subscription', 'status' => 'active', 'customer' => 'cus_1', 'trial_end' => null,
        'items' => ['object' => 'list', 'data' => [
            ['id' => 'si_a', 'object' => 'subscription_item', 'price' => ['id' => 'price_pro', 'product' => 'prod_pro'], 'quantity' => 1],
            ['id' => 'si_b', 'object' => 'subscription_item', 'price' => ['id' => 'price_usage', 'product' => 'prod_usage']],
        ]],
    ]];

    (new StripeGateway)->swapPlan($this->team, $plan);

    $update = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post' && str_contains($r['url'], "subscriptions/{$subscriptionId}"));
    $prices = collect($update['params']['items'] ?? [])->pluck('price')->filter()->values()->all();
    expect($prices)->toContain('price_pro')->toContain('price_usage');
});

it('sets the billing threshold on the subscription', function () {
    onPlan($this->team, 'price_free');
    $subscriptionId = $this->team->subscription('default')->stripe_id;
    $this->stripe->responses = ["subscriptions/{$subscriptionId}" => ['id' => $subscriptionId, 'object' => 'subscription', 'status' => 'active']];

    (new StripeGateway)->setThreshold($this->team, 10000);

    $update = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post');
    expect($update['params']['billing_thresholds'])->toBe(['amount_gte' => 10000, 'reset_billing_cycle_anchor' => 'false']); // the SDK form-encodes booleans
});

<?php

declare(strict_types=1);

use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Gateways\StripeGateway;
use App\Domains\Billing\Models\Plan;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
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

it('reports usage units to the meter with the record ulid as identifier', function () {
    (new StripeGateway)->reportUsage($this->team, 42, '01JUSAGE', Date::parse('2026-11-30 23:00:00'));

    $call = collect($this->stripe->requests)->last();
    expect($call['url'])->toContain('/v2/billing/meter_events')
        ->and($call['params'])->toMatchArray(['event_name' => 'upentra_managed_usage', 'identifier' => '01JUSAGE', 'timestamp' => '2026-11-30T23:59:59Z'])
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

    (new StripeGateway)->swapPlan($this->team, $plan, Plan::MONTH);

    $update = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post' && str_contains($r['url'], "subscriptions/{$subscriptionId}"));
    $prices = collect($update['params']['items'] ?? [])->pluck('price')->filter()->values()->all();
    expect($prices)->toContain('price_pro')->toContain('price_usage');
});

it('sets the billing threshold on the subscription', function () {
    onPlan($this->team, 'price_free');
    $subscriptionId = $this->team->subscription('default')->stripe_id;
    $this->stripe->responses = ["subscriptions/{$subscriptionId}" => ['id' => $subscriptionId, 'object' => 'subscription', 'status' => 'active']];

    (new StripeGateway)->setThreshold($this->team, 10000, $subscriptionId);

    $update = collect($this->stripe->requests)->first(fn ($r) => $r['method'] === 'post');
    expect($update['params']['billing_thresholds'])->toBe(['amount_gte' => 10000, 'reset_billing_cycle_anchor' => 'false']); // the SDK form-encodes booleans
});

it('counts a card only together with a valid subscription carrying the usage item', function () {
    $this->team->forceFill(['pm_type' => 'card', 'pm_last_four' => '4242'])->save();
    expect((new StripeGateway)->hasPaymentMethod($this->team->fresh()))->toBeFalse();

    onPlan($this->team, 'price_free');
    expect((new StripeGateway)->hasPaymentMethod($this->team->fresh()))->toBeTrue();
});

it('accepts a usage price of 0.001 cents per unit on the configured meter', function () {
    $this->stripe->responses = [
        'prices/price_usage' => ['id' => 'price_usage', 'object' => 'price', 'currency' => 'usd', 'unit_amount_decimal' => '0.001', 'recurring' => ['usage_type' => 'metered', 'meter' => 'mtr_1', 'interval' => 'month']],
        'billing/meters/mtr_1' => ['id' => 'mtr_1', 'object' => 'billing.meter', 'event_name' => 'upentra_managed_usage'],
    ];

    expect((new StripeGateway)->usagePriceProblem())->toBeNull();
});

it('names what is wrong with the usage price', function (array $price, string $eventName, string $problem) {
    $this->stripe->responses = [
        'prices/price_usage' => ['id' => 'price_usage', 'object' => 'price', 'currency' => 'usd', 'unit_amount_decimal' => '0.001', 'recurring' => ['usage_type' => 'metered', 'meter' => 'mtr_1', 'interval' => 'month'], ...$price],
        'billing/meters/mtr_1' => ['id' => 'mtr_1', 'object' => 'billing.meter', 'event_name' => $eventName],
    ];

    expect((new StripeGateway)->usagePriceProblem())->toBe($problem);
})->with([
    'whole cents' => [['unit_amount_decimal' => '1'], 'upentra_managed_usage', 'The usage price (price_usage) must cost 0.001 cents per unit; it costs 1.'],
    'not metered' => [['recurring' => ['usage_type' => 'licensed', 'interval' => 'month']], 'upentra_managed_usage', 'The usage price (price_usage) must be metered, on the meter for upentra_managed_usage.'],
    'other meter' => [[], 'other_event', 'The usage price (price_usage) is on the meter for other_event; usage is reported as upentra_managed_usage.'],
    'currency' => [['currency' => 'eur'], 'upentra_managed_usage', 'The usage price (price_usage) must be in USD.'],
]);

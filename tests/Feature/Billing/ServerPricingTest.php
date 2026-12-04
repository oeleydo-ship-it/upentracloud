<?php

declare(strict_types=1);

use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Billing\Services\ServerPricing;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Bus::fake();
    $this->billing = FakeBillingGateway::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'Platform fake', 'credentials' => ['token' => 't']]);
    ProviderRegion::query()->updateOrCreate(['provider_type' => ProviderType::Fake, 'slug' => 'fake-1'], ['name' => 'Fake 1', 'available' => true]);
    $this->size = ProviderSize::query()->updateOrCreate(['provider_type' => ProviderType::Fake, 'slug' => 'small'], [
        'name' => 'Small', 'cpus' => 1, 'memory_mb' => 1024, 'disk_gb' => 25, 'price_hourly' => '0.00700', 'price_monthly' => '5.00', 'currency' => 'USD', 'regions' => ['fake-1'], 'available' => true,
    ]);
});

function markup(string $scope, string $type, string $value, ?string $provider = null, ?string $size = null): MarkupRule
{
    return MarkupRule::query()->create(['scope' => $scope, 'provider_type' => $provider, 'size_slug' => $size, 'type' => $type, 'value' => $value]);
}

it('adds a percent or fixed monthly markup and derives the hourly price, rounding up', function () {
    markup('global', 'percent', '20');
    expect(app(ServerPricing::class)->quote($this->size))->toBe(['hourly' => '0.00822', 'monthly' => '6.00']);

    MarkupRule::query()->delete();
    markup('global', 'fixed', '2.33');
    expect(app(ServerPricing::class)->quote($this->size))->toBe(['hourly' => '0.01005', 'monthly' => '7.33']);

    MarkupRule::query()->delete();
    markup('global', 'percent', '33.33'); // 6.6665 → 6.67
    expect(app(ServerPricing::class)->quote($this->size)['monthly'])->toBe('6.67');
});

it('uses the most specific rule', function () {
    markup('global', 'percent', '10');
    expect(app(ServerPricing::class)->quote($this->size)['monthly'])->toBe('5.50');

    markup('provider', 'percent', '20', 'fake');
    expect(app(ServerPricing::class)->quote($this->size)['monthly'])->toBe('6.00');

    markup('provider_size', 'fixed', '1.00', 'fake', 'small');
    expect(app(ServerPricing::class)->quote($this->size)['monthly'])->toBe('6.00')
        ->and(app(ServerPricing::class)->rule($this->size)->scope)->toBe('provider_size');
});

it('has no price until a markup is set', function () {
    expect(fn () => app(ServerPricing::class)->quote($this->size))
        ->toThrow(ValidationException::class, "Managed servers aren't priced yet.");
    expect(app(ServerPricing::class)->monthlyOrNull($this->size))->toBeNull();
});

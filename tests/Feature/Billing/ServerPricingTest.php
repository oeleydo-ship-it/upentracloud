<?php

declare(strict_types=1);

use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\MarkupRule;
use App\Domains\Billing\Services\ServerPricing;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Servers\Actions\CreateServer;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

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

function managedServer(Team $team, User $by): Server
{
    return app(CreateServer::class)->handle($team, $by, ServerMode::Managed, ['name' => 'web-'.uniqid(), 'provider_type' => 'fake', 'region' => 'fake-1', 'size' => 'small']);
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

it('refuses managed servers until a markup is set', function () {
    expect(fn () => app(ServerPricing::class)->quote($this->size))
        ->toThrow(ValidationException::class, "Managed servers aren't priced yet.");
    expect(fn () => managedServer($this->team, $this->owner))->toThrow(ValidationException::class, "Managed servers aren't priced yet.");
});

it('snapshots the customer price on the server and never reprices it', function () {
    markup('global', 'percent', '20');
    $server = managedServer($this->team, $this->owner);

    expect($server->hourly_price)->toBe('0.00822')->and($server->monthly_cap)->toBe('6.00')
        ->and($server->hourly_cost)->toBe('0.00700')->and($server->monthly_cost)->toBe('5.00');

    MarkupRule::query()->update(['value' => '50']);
    expect($server->fresh()->monthly_cap)->toBe('6.00');
});

it('requires a card before a managed server', function () {
    markup('global', 'percent', '20');
    $this->billing->paymentMethod = false;

    try {
        managedServer($this->team, $this->owner);
        $this->fail('expected a validation error');
    } catch (ValidationException $e) {
        expect($e->errors()['payment'][0])->toBe('Add a card in Billing before creating a managed server.');
    }

    expect(Server::withoutTeamScope()->count())->toBe(0);
});

it('never prices own-provider or BYO servers', function () {
    $server = app(CreateServer::class)->handle($this->team, $this->owner, ServerMode::Byo, ['name' => 'box', 'ipv4' => '198.51.100.9']);

    expect($server->hourly_price)->toBeNull()->and($server->monthly_cap)->toBeNull();
});

it('shows managed sizes at the customer price on the create page', function () {
    markup('global', 'percent', '20');

    $this->actingAs($this->owner)->get('/servers/create')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('catalog.fake.sizes.0.managedPriceMonthly', '6.00'));
});

it('refuses new managed servers while an invoice is unpaid', function () {
    markup('global', 'percent', '20');
    $this->team->forceFill(['dunning_step' => 'grace', 'past_due_since' => now()])->save();

    try {
        managedServer($this->team->fresh(), $this->owner);
        $this->fail('expected a validation error');
    } catch (ValidationException $e) {
        expect($e->errors()['payment'][0])->toBe('Pay the overdue invoice in Billing before creating managed servers.');
    }
});

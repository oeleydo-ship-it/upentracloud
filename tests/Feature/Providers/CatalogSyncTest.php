<?php

declare(strict_types=1);

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\ProviderManager;
use Illuminate\Console\Scheduling\Schedule;

it('upserts regions and sizes with provider cost', function () {
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'P', 'credentials' => ['token' => 't']]);

    (new SyncProviderCatalog(ProviderType::Fake))->handle(app(ProviderManager::class));

    expect(ProviderRegion::query()->where('provider_type', 'fake')->pluck('slug')->sort()->values()->all())->toBe(['fake-1', 'fake-2']);
    $small = ProviderSize::query()->where('provider_type', 'fake')->where('slug', 'small')->sole();
    expect($small->price_monthly)->toBe('5.00')
        ->and($small->price_hourly)->toBe('0.00744')
        ->and($small->regions)->toBe(['fake-1', 'fake-2'])
        ->and($small->available)->toBeTrue();
});

it('marks sizes the provider stopped offering as unavailable', function () {
    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'P', 'credentials' => ['token' => 't']]);
    ProviderSize::query()->create([
        'provider_type' => 'fake', 'slug' => 'retired', 'name' => 'Old', 'cpus' => 1, 'memory_mb' => 512, 'disk_gb' => 10,
        'price_hourly' => '0.001', 'price_monthly' => '1.00', 'currency' => 'USD', 'regions' => ['fake-1'], 'available' => true,
    ]);

    (new SyncProviderCatalog(ProviderType::Fake))->handle(app(ProviderManager::class));

    expect(ProviderSize::query()->where('slug', 'retired')->sole()->available)->toBeFalse();
});

it('does nothing when no account of that type exists', function () {
    (new SyncProviderCatalog(ProviderType::Fake))->handle(app(ProviderManager::class));

    expect(ProviderSize::query()->count())->toBe(0);
});

it('is scheduled daily for every provider type', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->description, 'Sync provider catalog'));

    expect($events)->toHaveCount(3);
});

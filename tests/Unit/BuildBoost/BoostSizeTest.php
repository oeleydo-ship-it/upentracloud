<?php

declare(strict_types=1);

use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\BuildBoost\Enums\BuildMachineOutcome;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Providers\Enums\ProviderType;

it('maps each size to the provider machine type', function () {
    expect(BoostSize::Gb8->providerSize(ProviderType::DigitalOcean))->toBe('s-4vcpu-8gb')
        ->and(BoostSize::Gb8->providerSize(ProviderType::Hetzner))->toBe('cpx31')
        ->and(BoostSize::Gb16->providerSize(ProviderType::DigitalOcean))->toBe('s-8vcpu-16gb')
        ->and(BoostSize::Gb16->providerSize(ProviderType::Hetzner))->toBe('cpx41');
});

it('refuses Contabo as a boost provider', function () {
    BoostSize::Gb8->providerSize(ProviderType::Contabo);
})->throws(InvalidArgumentException::class);

it('knows the next size up, its label and price setting', function () {
    expect(BoostSize::Gb8->bigger())->toBe(BoostSize::Gb16)
        ->and(BoostSize::Gb16->bigger())->toBeNull()
        ->and(BoostSize::Gb8->label())->toBe('8 GB')
        ->and(BoostSize::Gb16->label())->toBe('16 GB')
        ->and(BoostSize::Gb8->priceSetting())->toBe(PlatformSettingKey::BuildBoostPrice8gb)
        ->and(BoostSize::Gb16->priceSetting())->toBe(PlatformSettingKey::BuildBoostPrice16gb);
});

it('charges exactly the outcomes that did the customer work', function () {
    $charged = collect(BuildMachineOutcome::cases())->filter->charged()->map->value->values()->all();

    expect($charged)->toBe(['succeeded', 'build_failed', 'cancelled', 'timed_out']);
});

it('defaults the boost settings', function () {
    expect(PlatformSettingKey::BuildBoostEnabled->default())->toBeFalse()
        ->and(PlatformSettingKey::BuildBoostProvider->default())->toBe('digitalocean')
        ->and(PlatformSettingKey::BuildBoostPrice8gb->default())->toBe('0.01')
        ->and(PlatformSettingKey::BuildBoostPrice16gb->default())->toBe('0.02')
        ->and(PlatformSettingKey::BuildBoostTeamLimit->default())->toBe(2)
        ->and(PlatformSettingKey::BuildBoostPlatformLimit->default())->toBe(10)
        ->and(PlatformSettingKey::BuildBoostBucketSecret->default())->toBeNull();
});

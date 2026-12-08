<?php

declare(strict_types=1);

use App\Domains\BuildBoost\Services\BoostRegion;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Servers\Models\Server;
use App\Models\User;

it('uses the server region when the server is on the boost provider', function () {
    $server = Server::factory()->create(['provider_type' => ProviderType::DigitalOcean, 'region' => 'sfo3']);

    expect(app(BoostRegion::class)->for($server, ProviderType::DigitalOcean))->toBe('sfo3');
});

it('picks the boost provider region on the server\'s continent', function (ProviderType $serverProvider, string $region, ProviderType $boost, string $expected) {
    $server = Server::factory()->create(['provider_type' => $serverProvider, 'region' => $region]);

    expect(app(BoostRegion::class)->for($server, $boost))->toBe($expected);
})->with([
    'hetzner eu → do' => [ProviderType::Hetzner, 'fsn1', ProviderType::DigitalOcean, 'fra1'],
    'hetzner us → do' => [ProviderType::Hetzner, 'ash', ProviderType::DigitalOcean, 'nyc3'],
    'do asia → hetzner' => [ProviderType::DigitalOcean, 'sgp1', ProviderType::Hetzner, 'sin'],
    'contabo uk → do' => [ProviderType::Contabo, 'UK', ProviderType::DigitalOcean, 'fra1'],
    'do sydney → do (same provider)' => [ProviderType::DigitalOcean, 'syd1', ProviderType::DigitalOcean, 'syd1'],
]);

it('falls back to the default managed region for a server with no known region', function () {
    $admin = User::factory()->create();
    app(PlatformSettings::class)->set(PlatformSettingKey::DefaultManagedProvider, 'digitalocean', $admin);
    app(PlatformSettings::class)->set(PlatformSettingKey::DefaultManagedRegion, 'ams3', $admin);
    $server = Server::factory()->create(['provider_type' => null, 'region' => null]);

    expect(app(BoostRegion::class)->for($server, ProviderType::DigitalOcean))->toBe('ams3');
});

it('falls back to Europe when nothing else applies', function () {
    $server = Server::factory()->create(['provider_type' => null, 'region' => null]);

    expect(app(BoostRegion::class)->for($server, ProviderType::Hetzner))->toBe('fsn1');
});

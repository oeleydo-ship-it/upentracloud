<?php

declare(strict_types=1);

use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderServerStatus;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\ProviderManager;

function fakeProvider(): FakeProvider
{
    $provider = app(ProviderManager::class)->forType(ProviderType::Fake, ['token' => 'anything']);
    expect($provider)->toBeInstanceOf(FakeProvider::class);

    return $provider;
}

it('creates a server that becomes active with an IP after one poll', function () {
    $provider = fakeProvider();

    $created = $provider->createServer(new CreateServerData('web-1', 'fake-1', 'small', '#cloud-config'));

    expect($created->status)->toBe(ProviderServerStatus::Provisioning)
        ->and($created->ipv4)->toBeNull();

    $polled = $provider->getServer($created->id);
    expect($polled->status)->toBe(ProviderServerStatus::Active)
        ->and($polled->ipv4)->toBe('203.0.113.10');
});

it('shares state between instances so jobs see servers created earlier', function () {
    $created = fakeProvider()->createServer(new CreateServerData('web-1', 'fake-1', 'small', ''));

    expect(fakeProvider()->getServer($created->id)->id)->toBe($created->id)
        ->and(app(FakeProvider::class)->createCalls())->toBe(1);
});

it('supports power actions and deletion', function () {
    $provider = fakeProvider();
    $id = $provider->createServer(new CreateServerData('web-1', 'fake-1', 'small', ''))->id;
    $provider->getServer($id);

    $provider->powerOff($id);
    expect($provider->getServer($id)->status)->toBe(ProviderServerStatus::Off);
    $provider->powerOn($id);
    expect($provider->getServer($id)->status)->toBe(ProviderServerStatus::Active);

    $provider->deleteServer($id);
    expect(fn () => $provider->getServer($id))->toThrow(ProviderException::class);
});

it('can be told to fail the next create', function () {
    app(FakeProvider::class)->failNextCreate(new ProviderRateLimited('Slow down', 12));

    expect(fn () => fakeProvider()->createServer(new CreateServerData('a', 'fake-1', 'small', '')))
        ->toThrow(ProviderRateLimited::class);
    expect(fakeProvider()->createServer(new CreateServerData('a', 'fake-1', 'small', ''))->id)->toBeString();
});

it('lists a catalog', function () {
    expect(fakeProvider()->listRegions()->pluck('slug')->all())->toContain('fake-1')
        ->and(fakeProvider()->listSizes()->first()?->slug)->toBe('small')
        ->and(fakeProvider()->validateCredentials())->toBeTrue();
});

it('refuses the fake provider in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => app(ProviderManager::class)->forType(ProviderType::Fake, []))
        ->toThrow(ProviderException::class, 'not available');
});

it('carries a retry-after on rate limits', function () {
    expect((new ProviderRateLimited('x', 42))->retryAfter)->toBe(42);
});

it('lists fake servers by label with their creation time', function () {
    \Illuminate\Support\Facades\Date::setTestNow('2026-12-09 10:00:00');
    $fake = fakeProvider();
    $fake->createServer(new \App\Domains\Providers\Data\CreateServerData('upentra-build-A', 'fake-1', 'fake-8gb', '', ['upentra' => 'build-boost']));
    $fake->createServer(new \App\Domains\Providers\Data\CreateServerData('web-1', 'fake-1', 'small', ''));

    $servers = $fake->listByLabel('upentra', 'build-boost');

    expect($servers)->toHaveCount(1)
        ->and($servers[0]->name)->toBe('upentra-build-A')
        ->and($servers[0]->createdAt?->toDateTimeString())->toBe('2026-12-09 10:00:00');
});

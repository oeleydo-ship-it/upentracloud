<?php

declare(strict_types=1);

use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Enums\ProviderServerStatus;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\ProviderManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const DO_TOKEN = 'dop_v1_test_token_123';

function doFixture(string $name): array
{
    return json_decode((string) file_get_contents(base_path("tests/Support/fixtures/digitalocean/{$name}.json")), true);
}

function digitalOcean(): CloudProvider
{
    return app(ProviderManager::class)->forType(ProviderType::DigitalOcean, ['token' => DO_TOKEN]);
}

beforeEach(fn () => Http::preventStrayRequests());

it('creates an Ubuntu 24.04 droplet with cloud-init and tags', function () {
    Http::fake(['api.digitalocean.com/v2/droplets' => Http::response(doFixture('droplet-create'), 202)]);

    $server = digitalOcean()->createServer(new CreateServerData('web-1', 'fra1', 's-1vcpu-1gb', "#cloud-config\n"));

    expect($server->id)->toBe('3164494')
        ->and($server->status)->toBe(ProviderServerStatus::Provisioning)
        ->and($server->ipv4)->toBeNull();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://api.digitalocean.com/v2/droplets'
        && $request->hasHeader('Authorization', 'Bearer '.DO_TOKEN)
        && $request['image'] === 'ubuntu-24-04-x64'
        && $request['region'] === 'fra1'
        && $request['size'] === 's-1vcpu-1gb'
        && $request['user_data'] === "#cloud-config\n"
        && $request['tags'] === ['upentra']
        && $request['ipv6'] === true);
});

it('maps an active droplet to its public addresses', function () {
    Http::fake(['api.digitalocean.com/v2/droplets/3164494' => Http::response(doFixture('droplet-active'))]);

    $server = digitalOcean()->getServer('3164494');

    expect($server->status)->toBe(ProviderServerStatus::Active)
        ->and($server->ipv4)->toBe('104.236.32.182')
        ->and($server->ipv6)->toBe('2604:a880:0:1010::18a:a001');
});

it('sends power and resize actions', function (string $method, array $args, array $body) {
    Http::fake(['api.digitalocean.com/v2/droplets/3164494/actions' => Http::response(['action' => ['id' => 1]], 201)]);

    digitalOcean()->{$method}(...$args);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.digitalocean.com/v2/droplets/3164494/actions'
        && $request->data() === $body);
})->with([
    ['powerOn', ['3164494'], ['type' => 'power_on']],
    ['powerOff', ['3164494'], ['type' => 'power_off']],
    ['reboot', ['3164494'], ['type' => 'reboot']],
    ['resize', ['3164494', 's-2vcpu-4gb'], ['type' => 'resize', 'size' => 's-2vcpu-4gb', 'disk' => false]],
]);

it('deletes a droplet', function () {
    Http::fake(['api.digitalocean.com/v2/droplets/3164494' => Http::response(null, 204)]);

    digitalOcean()->deleteServer('3164494');

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('lists regions and sizes with provider cost', function () {
    Http::fake([
        'api.digitalocean.com/v2/regions*' => Http::response(doFixture('regions')),
        'api.digitalocean.com/v2/sizes*' => Http::response(doFixture('sizes')),
    ]);

    $regions = digitalOcean()->listRegions();
    $sizes = digitalOcean()->listSizes();

    expect($regions->pluck('slug')->all())->toBe(['nyc1', 'fra1', 'ams2'])
        ->and($regions->firstWhere('slug', 'ams2')?->available)->toBeFalse()
        ->and($sizes)->toHaveCount(2);

    $small = $sizes->firstWhere('slug', 's-1vcpu-1gb');
    expect($small?->priceHourly)->toBe('0.00893')
        ->and($small?->priceMonthly)->toBe('6.00')
        ->and($small?->currency)->toBe('USD')
        ->and($small?->memoryMb)->toBe(1024)
        ->and($small?->cpus)->toBe(1)
        ->and($small?->diskGb)->toBe(25)
        ->and($small?->regions)->toBe(['nyc1', 'fra1']);
});

it('validates credentials against the account endpoint', function () {
    Http::fake(['api.digitalocean.com/v2/account' => Http::sequence()
        ->push(doFixture('account'))
        ->push(doFixture('unauthorized'), 401)]);

    expect(digitalOcean()->validateCredentials())->toBeTrue()
        ->and(digitalOcean()->validateCredentials())->toBeFalse();
});

it('raises a rate limit with the reset delay', function () {
    Http::fake(['api.digitalocean.com/*' => Http::response(doFixture('rate-limited'), 429, [
        'ratelimit-reset' => (string) (now()->getTimestamp() + 17),
    ])]);

    try {
        digitalOcean()->getServer('1');
        $this->fail('Expected a rate limit');
    } catch (ProviderRateLimited $e) {
        expect($e->retryAfter)->toBeGreaterThanOrEqual(15)->toBeLessThanOrEqual(18);
    }
});

it('explains a rejected token without leaking it', function () {
    Http::fake(['api.digitalocean.com/*' => Http::response(doFixture('unauthorized'), 401)]);

    try {
        digitalOcean()->getServer('1');
        $this->fail('Expected an exception');
    } catch (ProviderException $e) {
        expect($e)->not->toBeInstanceOf(ProviderRateLimited::class)
            ->and($e->getMessage())->toBe('The DigitalOcean token was rejected. Check it has read and write scope.')
            ->and($e->getMessage())->not->toContain(DO_TOKEN);
    }
});

it('wraps server errors in a provider exception', function () {
    Http::fake(['api.digitalocean.com/*' => Http::response(['message' => 'boom'], 503)]);

    expect(fn () => digitalOcean()->getServer('1'))
        ->toThrow(ProviderException::class, 'DigitalOcean is having trouble (HTTP 503). Try again in a few minutes.');
});

it('lists droplets carrying an Upentra label, with name and creation time', function () {
    Http::fake(['api.digitalocean.com/v2/droplets*' => Http::response(['droplets' => [
        ['id' => 11, 'name' => 'upentra-build-01ABC', 'status' => 'active', 'created_at' => '2026-12-09T10:00:00Z', 'networks' => []],
        ['id' => 12, 'name' => 'upentra-build-01DEF', 'status' => 'new', 'created_at' => '2026-12-09T10:05:00Z', 'networks' => []],
    ], 'links' => []])]);

    $servers = digitalOcean()->listByLabel('upentra', 'build-boost');

    expect($servers)->toHaveCount(2)
        ->and($servers[0]->id)->toBe('11')
        ->and($servers[0]->name)->toBe('upentra-build-01ABC')
        ->and($servers[0]->createdAt?->toIso8601String())->toBe('2026-12-09T10:00:00+00:00');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'tag_name=upentra-build-boost'));
});

it('creates a droplet from a given image', function () {
    Http::fake(['api.digitalocean.com/v2/droplets' => Http::response(doFixture('droplet-create'), 202)]);

    digitalOcean()->createServer(new CreateServerData('b-1', 'fra1', 's-4vcpu-8gb', "#!/bin/bash\n", image: 'ubuntu-22-04-x64'));

    Http::assertSent(fn (Request $request) => $request['image'] === 'ubuntu-22-04-x64');
});

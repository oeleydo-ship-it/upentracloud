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

const HETZNER_TOKEN = 'hcloud_test_token_456';

function hetznerFixture(string $name): array
{
    return json_decode((string) file_get_contents(base_path("tests/Support/fixtures/hetzner/{$name}.json")), true);
}

function hetzner(): CloudProvider
{
    return app(ProviderManager::class)->forType(ProviderType::Hetzner, ['token' => HETZNER_TOKEN]);
}

beforeEach(fn () => Http::preventStrayRequests());

it('creates an Ubuntu 24.04 server with cloud-init and labels', function () {
    Http::fake(['api.hetzner.cloud/v1/servers' => Http::response(hetznerFixture('server-create'), 201)]);

    $server = hetzner()->createServer(new CreateServerData('web-1', 'fsn1', 'cx22', "#cloud-config\n"));

    expect($server->id)->toBe('42')
        ->and($server->status)->toBe(ProviderServerStatus::Provisioning);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://api.hetzner.cloud/v1/servers'
        && $request->hasHeader('Authorization', 'Bearer '.HETZNER_TOKEN)
        && $request['image'] === 'ubuntu-24.04'
        && $request['server_type'] === 'cx22'
        && $request['location'] === 'fsn1'
        && $request['user_data'] === "#cloud-config\n"
        && $request['labels'] === ['managed_by' => 'upentra']);
});

it('maps a running server to its addresses', function () {
    Http::fake(['api.hetzner.cloud/v1/servers/42' => Http::response(hetznerFixture('server-running'))]);

    $server = hetzner()->getServer('42');

    expect($server->status)->toBe(ProviderServerStatus::Active)
        ->and($server->ipv4)->toBe('1.2.3.4')
        ->and($server->ipv6)->toBe('2001:db8::1');
});

it('sends power and resize actions', function (string $method, array $args, string $path, array $body) {
    Http::fake(["api.hetzner.cloud/v1/servers/42/actions/{$path}" => Http::response(['action' => ['id' => 1]], 201)]);

    hetzner()->{$method}(...$args);

    Http::assertSent(fn (Request $request) => $request->url() === "https://api.hetzner.cloud/v1/servers/42/actions/{$path}"
        && $request->data() === $body);
})->with([
    ['powerOn', ['42'], 'poweron', []],
    ['powerOff', ['42'], 'poweroff', []],
    ['reboot', ['42'], 'reboot', []],
    ['resize', ['42', 'cx32'], 'change_type', ['server_type' => 'cx32', 'upgrade_disk' => false]],
]);

it('lists locations and server types with gross prices in EUR', function () {
    Http::fake([
        'api.hetzner.cloud/v1/locations*' => Http::response(hetznerFixture('locations')),
        'api.hetzner.cloud/v1/server_types*' => Http::response(hetznerFixture('server-types')),
    ]);

    expect(hetzner()->listRegions()->pluck('slug')->all())->toBe(['fsn1', 'nbg1']);

    $sizes = hetzner()->listSizes();
    $cx22 = $sizes->firstWhere('slug', 'cx22');
    expect($cx22?->priceHourly)->toBe('0.00714')
        ->and($cx22?->priceMonthly)->toBe('4.51')
        ->and($cx22?->currency)->toBe('EUR')
        ->and($cx22?->memoryMb)->toBe(4096)
        ->and($cx22?->cpus)->toBe(2)
        ->and($cx22?->diskGb)->toBe(40)
        ->and($cx22?->regions)->toBe(['fsn1', 'nbg1'])
        ->and($sizes->firstWhere('slug', 'cx11')?->available)->toBeFalse();
});

it('raises a rate limit and explains a rejected token', function () {
    Http::fake(['api.hetzner.cloud/*' => Http::sequence()
        ->push(hetznerFixture('rate-limited'), 429, ['RateLimit-Reset' => (string) (now()->getTimestamp() + 20)])
        ->push(hetznerFixture('unauthorized'), 401)]);

    expect(fn () => hetzner()->getServer('42'))->toThrow(ProviderRateLimited::class);

    try {
        hetzner()->getServer('42');
        $this->fail('Expected an exception');
    } catch (ProviderException $e) {
        expect($e->getMessage())->toBe('The Hetzner Cloud token was rejected. Check it has read and write access.')
            ->and($e->getMessage())->not->toContain(HETZNER_TOKEN);
    }
});

it('validates credentials', function () {
    Http::fake(['api.hetzner.cloud/v1/servers*' => Http::sequence()
        ->push(['servers' => []])
        ->push(hetznerFixture('unauthorized'), 401)]);

    expect(hetzner()->validateCredentials())->toBeTrue()
        ->and(hetzner()->validateCredentials())->toBeFalse();
});

it('lists servers carrying an Upentra label, with name and creation time', function () {
    Http::fake(['api.hetzner.cloud/v1/servers*' => Http::response(['servers' => [
        ['id' => 7, 'name' => 'upentra-build-01ABC', 'status' => 'running', 'created' => '2026-12-09T10:00:00+00:00', 'public_net' => []],
    ], 'meta' => ['pagination' => ['next_page' => null]]])]);

    $servers = hetzner()->listByLabel('upentra', 'build-boost');

    expect($servers)->toHaveCount(1)
        ->and($servers[0]->id)->toBe('7')
        ->and($servers[0]->name)->toBe('upentra-build-01ABC')
        ->and($servers[0]->createdAt?->toIso8601String())->toBe('2026-12-09T10:00:00+00:00');
    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'label_selector=upentra==build-boost'));
});

<?php

declare(strict_types=1);

use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Enums\ProviderServerStatus;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\ProviderManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const CONTABO_CREDENTIALS = [
    'client_id' => 'INT-123',
    'client_secret' => 'contabo-client-secret',
    'api_user' => 'ops@example.com',
    'api_password' => 'contabo-api-password',
];

const CONTABO_TOKEN_URL = 'auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token';

function contabo(): CloudProvider
{
    return app(ProviderManager::class)->forType(ProviderType::Contabo, CONTABO_CREDENTIALS);
}

/** @param  array<string, mixed>  $overrides */
function contaboInstance(array $overrides = []): array
{
    return array_replace_recursive([
        'instanceId' => 202001,
        'displayName' => 'web-1-abc123 (01jxserver)',
        'name' => 'vmi202001',
        'status' => 'running',
        'region' => 'EU',
        'productId' => 'V91',
        'cancelDate' => null,
        'ipConfig' => [
            'v4' => ['ip' => '203.0.113.10', 'netmaskCidr' => 22, 'gateway' => '203.0.113.1'],
            'v6' => ['ip' => '2001:db8::10', 'netmaskCidr' => 64, 'gateway' => 'fe80::1'],
        ],
    ], $overrides);
}

function fakeContaboToken(int $expiresIn = 300): void
{
    Http::fake([CONTABO_TOKEN_URL => Http::response(['access_token' => 'contabo-access-token', 'expires_in' => $expiresIn])]);
}

beforeEach(function () {
    Http::preventStrayRequests();
    Cache::flush();
});

it('signs in with the password grant, caches the token and sends a request id', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances/202001' => Http::response(['data' => [contaboInstance()]])]);

    contabo()->getServer('202001');
    contabo()->getServer('202001');

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), CONTABO_TOKEN_URL)
        && $r['grant_type'] === 'password'
        && $r['client_id'] === 'INT-123'
        && $r['client_secret'] === 'contabo-client-secret'
        && $r['username'] === 'ops@example.com'
        && $r['password'] === 'contabo-api-password');
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.contabo.com/')
        && $r->hasHeader('Authorization', 'Bearer contabo-access-token')
        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $r->header('x-request-id')[0] ?? '') === 1);
});

it('creates a monthly Ubuntu 24.04 instance as root with cloud-init and an SSH key secret', function () {
    fakeContaboToken();
    Http::fake([
        'api.contabo.com/v1/compute/images*' => Http::response(['data' => [
            ['imageId' => 'img-2204', 'name' => 'ubuntu-22.04', 'version' => '22.04', 'standardImage' => true],
            ['imageId' => 'img-2404', 'name' => 'ubuntu-24.04', 'version' => '24.04', 'standardImage' => true],
        ]]),
        'api.contabo.com/v1/secrets?*' => Http::response(['data' => []]),
        'api.contabo.com/v1/secrets' => Http::response(['data' => [['secretId' => 77, 'name' => 'upentra-x', 'type' => 'ssh']]], 201),
        'api.contabo.com/v1/compute/instances' => Http::response(['data' => [['instanceId' => 202001, 'status' => 'provisioning']]], 201),
    ]);

    $server = contabo()->createServer(new CreateServerData(
        'web-1-abc123', 'EU', 'V91', "#cloud-config\n", ['upentra_server' => '01jxserver'], 'ssh-ed25519 AAAAC3Nza test',
    ));

    expect($server->id)->toBe('202001')
        ->and($server->status)->toBe(ProviderServerStatus::Provisioning)
        ->and($server->ipv4)->toBeNull();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.contabo.com/v1/secrets'
        && $r['type'] === 'ssh' && $r['value'] === 'ssh-ed25519 AAAAC3Nza test');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.contabo.com/v1/compute/instances'
        && $r['imageId'] === 'img-2404'
        && $r['productId'] === 'V91'
        && $r['region'] === 'EU'
        && $r['period'] === 1
        && $r['defaultUser'] === 'root'
        && $r['userData'] === "#cloud-config\n"
        && $r['sshKeys'] === [77]
        && $r['displayName'] === 'web-1-abc123 (01jxserver)');
});

it('reuses an existing SSH key secret', function () {
    fakeContaboToken();
    Http::fake([
        'api.contabo.com/v1/compute/images*' => Http::response(['data' => [['imageId' => 'img-2404', 'name' => 'ubuntu-24.04', 'version' => '24.04']]]),
        'api.contabo.com/v1/secrets?*' => Http::response(['data' => [['secretId' => 55]]]),
        'api.contabo.com/v1/compute/instances' => Http::response(['data' => [['instanceId' => 1, 'status' => 'provisioning']]], 201),
    ]);

    contabo()->createServer(new CreateServerData('web', 'EU', 'V91', '', [], 'ssh-ed25519 AAAA'));

    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.contabo.com/v1/secrets');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.contabo.com/v1/compute/instances' && $r['sshKeys'] === [55]);
});

it('fails clearly when no Ubuntu 24.04 image is offered', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/images*' => Http::response(['data' => [['imageId' => 'x', 'name' => 'debian-12', 'version' => '12']]])]);

    contabo()->createServer(new CreateServerData('web', 'EU', 'V91', ''));
})->throws(ProviderException::class, 'Ubuntu 24.04');

it('maps instance status and addresses', function (string $status, ProviderServerStatus $expected) {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances/202001' => Http::response(['data' => [contaboInstance(['status' => $status])]])]);

    $server = contabo()->getServer('202001');

    expect($server->status)->toBe($expected)
        ->and($server->ipv4)->toBe('203.0.113.10')
        ->and($server->ipv6)->toBe('2001:db8::10');
})->with([
    ['running', ProviderServerStatus::Active],
    ['provisioning', ProviderServerStatus::Provisioning],
    ['installing', ProviderServerStatus::Provisioning],
    ['stopped', ProviderServerStatus::Off],
    ['error', ProviderServerStatus::Unknown],
]);

it('finds the instance by its Upentra label, skipping cancelled ones', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances?*' => Http::response(['data' => [
        contaboInstance(['instanceId' => 1, 'cancelDate' => '2026-12-31']),
        contaboInstance(['instanceId' => 2, 'displayName' => 'other (01jxother)']),
        contaboInstance(['instanceId' => 3]),
    ]])]);

    expect(contabo()->findByLabel('upentra_server', '01jxserver')?->id)->toBe('3');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/compute/instances?') && $r['search'] === '01jxserver');
});

it('returns null when no instance carries the label', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances?*' => Http::response(['data' => []])]);

    expect(contabo()->findByLabel('upentra_server', '01jxserver'))->toBeNull();
});

it('cancels the instance instead of deleting it', function () {
    fakeContaboToken();
    Http::fake([
        'api.contabo.com/v1/compute/instances/202001/cancel' => Http::response(['data' => [['instanceId' => 202001, 'cancelDate' => '2026-12-31']]], 201),
        'api.contabo.com/v1/compute/instances/202001' => Http::response(['data' => [contaboInstance()]]),
    ]);

    contabo()->deleteServer('202001');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.contabo.com/v1/compute/instances/202001/cancel');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

it('treats an already cancelled instance as deleted', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances/202001' => Http::response(['data' => [contaboInstance(['cancelDate' => '2026-12-31'])]])]);

    contabo()->deleteServer('202001');

    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/cancel'));
});

it('reports a missing instance as not found', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances/9' => Http::response(['statusCode' => 404, 'message' => 'Not Found'], 404)]);

    contabo()->deleteServer('9');
})->throws(ProviderServerNotFound::class);

it('sends power actions', function (string $method, string $action) {
    fakeContaboToken();
    Http::fake(["api.contabo.com/v1/compute/instances/202001/actions/{$action}" => Http::response(['data' => [['action' => $action]]], 201)]);

    contabo()->{$method}('202001');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === "https://api.contabo.com/v1/compute/instances/202001/actions/{$action}");
})->with([
    ['powerOn', 'start'],
    ['powerOff', 'stop'],
    ['reboot', 'restart'],
]);

it('refuses to resize through the API', function () {
    contabo()->resize('202001', 'V92');
})->throws(ProviderException::class, 'control panel');

it('creates snapshots with a name Contabo accepts', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances/202001/snapshots' => Http::response(['data' => [['snapshotId' => 'snap1']]], 201)]);

    contabo()->snapshot('202001', 'before_upgrade: 2026/12/04 10:00 extra long name');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/snapshots')
        && strlen($r['name']) <= 30
        && preg_match('/^[A-Za-z0-9 -]+$/', $r['name']) === 1);
});

it('lists one region per region slug for VPS data centers and no sizes', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/data-centers*' => Http::response(['data' => [
        ['name' => 'European Union 1', 'slug' => 'EU1', 'capabilities' => ['VPS', 'VDS'], 'regionName' => 'European Union', 'regionSlug' => 'EU'],
        ['name' => 'European Union 2', 'slug' => 'EU2', 'capabilities' => ['VPS'], 'regionName' => 'European Union', 'regionSlug' => 'EU'],
        ['name' => 'United States Central 1', 'slug' => 'US-central-1', 'capabilities' => ['VPS'], 'regionName' => 'United States (Central)', 'regionSlug' => 'US-central'],
        ['name' => 'Storage only', 'slug' => 'S3', 'capabilities' => ['Object-Storage'], 'regionName' => 'S3 land', 'regionSlug' => 'S3'],
    ]])]);

    $regions = contabo()->listRegions();

    expect($regions->pluck('slug')->all())->toBe(['EU', 'US-central'])
        ->and($regions->first()->name)->toBe('European Union')
        ->and(contabo()->listSizes())->toBeEmpty();
});

it('validates credentials and rejects bad ones', function () {
    Http::fake([
        CONTABO_TOKEN_URL => Http::sequence()
            ->push(['access_token' => 'ok', 'expires_in' => 300])
            ->push(['error' => 'invalid_grant'], 401),
        'api.contabo.com/v1/compute/instances*' => Http::response(['data' => []]),
    ]);

    expect(contabo()->validateCredentials())->toBeTrue();

    Cache::flush();

    expect(contabo()->validateCredentials())->toBeFalse();
});

it('never leaks credentials in errors', function () {
    Http::fake([CONTABO_TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'contabo-client-secret bad'], 401)]);

    try {
        contabo()->getServer('1');
    } catch (ProviderException $e) {
        expect($e->getMessage())->not->toContain('contabo-client-secret')->not->toContain('contabo-api-password');

        return;
    }

    $this->fail('Expected a ProviderException.');
});

it('surfaces rate limits', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/compute/instances/1' => Http::response([], 429, ['Retry-After' => '12'])]);

    contabo()->getServer('1');
})->throws(ProviderRateLimited::class);

it('syncs regions but leaves admin-entered sizes alone', function () {
    fakeContaboToken();
    Http::fake(['api.contabo.com/v1/data-centers*' => Http::response(['data' => [
        ['name' => 'European Union 1', 'slug' => 'EU1', 'capabilities' => ['VPS'], 'regionName' => 'European Union', 'regionSlug' => 'EU'],
    ]])]);

    ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Contabo, 'name' => 'Contabo', 'credentials' => CONTABO_CREDENTIALS]);
    ProviderSize::query()->create([
        'provider_type' => ProviderType::Contabo, 'slug' => 'V91', 'name' => 'Cloud VPS 10', 'cpus' => 4, 'memory_mb' => 8192,
        'disk_gb' => 75, 'price_hourly' => '0.00616', 'price_monthly' => '4.50', 'currency' => 'EUR', 'regions' => ['EU'], 'available' => true,
    ]);

    (new SyncProviderCatalog(ProviderType::Contabo))->handle(app(ProviderManager::class));

    expect(ProviderRegion::query()->where('provider_type', ProviderType::Contabo)->pluck('slug')->all())->toBe(['EU'])
        ->and(ProviderSize::query()->where('provider_type', ProviderType::Contabo)->where('available', true)->count())->toBe(1);
});

it('lists no servers by label: Contabo never runs build machines', function () {
    Http::preventStrayRequests();

    expect(contabo()->listByLabel('upentra', 'build-boost'))->toHaveCount(0);
});

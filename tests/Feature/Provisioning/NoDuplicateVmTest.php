<?php

declare(strict_types=1);

use App\Domains\Providers\Data\CreateServerData;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\ProviderManager;
use App\Domains\Provisioning\Steps\CreateProviderServer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\KeyGenerator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function pendingFakeServer(): Server
{
    $account = ProviderAccount::query()->create(['team_id' => null, 'type' => ProviderType::Fake, 'name' => 'P', 'credentials' => ['token' => 't']]);
    $server = Server::factory()->create(['provider_account_id' => $account->id, 'status' => ServerStatus::Pending, 'name' => 'web']);
    $pair = (new KeyGenerator)->ed25519('x');
    SshKey::query()->create(['server_id' => $server->id, 'public_key' => $pair['public'], 'private_key' => $pair['private'], 'fingerprint' => $pair['fingerprint']]);

    return $server;
}

it('adopts a VM the provider created even though the create call failed', function () {
    $server = pendingFakeServer();
    app(FakeProvider::class)->createButFail(new ProviderException('DigitalOcean is having trouble (HTTP 504).'));

    expect(fn () => (new CreateProviderServer($server->id))->handle())->toThrow(ProviderException::class);
    (new CreateProviderServer($server->id))->handle();

    $server = Server::withoutTeamScope()->findOrFail($server->id);
    expect(app(FakeProvider::class)->serverCount())->toBe(1)
        ->and(app(FakeProvider::class)->createCalls())->toBe(1)
        ->and($server->provider_server_id)->not->toBeNull()
        ->and($server->status)->toBe(ServerStatus::WaitingForIp);
});

it('gives the VM a provider-side name that is unique across teams', function () {
    $server = pendingFakeServer();

    (new CreateProviderServer($server->id))->handle();

    expect(app(FakeProvider::class)->lastName())->toBe('web-'.strtolower(substr($server->ulid, -6)));
});

it('waits between attempts', function () {
    expect((new CreateProviderServer(1))->backoff())->toBe([15, 30, 60, 120]);
});

it('never repeats a create request on its own', function () {
    Http::preventStrayRequests();
    $attempts = 0;
    Http::fake(['api.digitalocean.com/v2/droplets' => function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('timed out');
    }]);
    $provider = app(ProviderManager::class)->forType(ProviderType::DigitalOcean, ['token' => 't']);

    expect(fn () => $provider->createServer(new CreateServerData('a', 'fra1', 's', '')))
        ->toThrow(ProviderException::class);
    expect($attempts)->toBe(1);
});

it('finds DigitalOcean droplets by their Upentra tag', function () {
    Http::preventStrayRequests();
    Http::fake(['api.digitalocean.com/v2/droplets*' => Http::response(['droplets' => [
        json_decode((string) file_get_contents(base_path('tests/Support/fixtures/digitalocean/droplet-active.json')), true)['droplet'],
    ]])]);

    $found = app(ProviderManager::class)->forType(ProviderType::DigitalOcean, ['token' => 't'])->findByLabel('upentra_server', '01abc');

    expect($found?->id)->toBe('3164494');
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'tag_name=upentra_server-01abc'));
});

it('finds Hetzner servers by label and explains name clashes', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.hetzner.cloud/v1/servers?*' => Http::response(['servers' => []]),
        'api.hetzner.cloud/v1/servers' => Http::response(['error' => ['code' => 'uniqueness_error', 'message' => 'server name is already used']], 409),
    ]);
    $hetzner = app(ProviderManager::class)->forType(ProviderType::Hetzner, ['token' => 't']);

    expect($hetzner->findByLabel('upentra_server', '01abc'))->toBeNull();
    Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'label_selector=upentra_server==01abc'));

    expect(fn () => $hetzner->createServer(new CreateServerData('web-1', 'fsn1', 'cx22', '')))
        ->toThrow(ProviderException::class, 'Hetzner Cloud refused the request: server name is already used');
});

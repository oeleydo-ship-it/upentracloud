<?php

declare(strict_types=1);

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

const CONTABO_FORM = [
    'name' => 'My Contabo',
    'client_id' => 'INT-123',
    'client_secret' => 'secret-1',
    'api_user' => 'ops@example.com',
    'api_password' => 'pw-1',
];

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake([SyncProviderCatalog::class]);
    Cache::flush();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = $this->owner->personalTeam();
});

function fakeContaboApi(int $tokenStatus = 200): void
{
    Http::fake([
        'auth.contabo.com/*' => $tokenStatus === 200
            ? Http::response(['access_token' => 'at', 'expires_in' => 300])
            : Http::response(['error' => 'invalid_grant'], $tokenStatus),
        'api.contabo.com/v1/compute/instances*' => Http::response(['data' => []]),
        'api.contabo.com/v1/data-centers*' => Http::response(['data' => [
            ['name' => 'European Union 1', 'slug' => 'EU1', 'capabilities' => ['VPS'], 'regionName' => 'European Union', 'regionSlug' => 'EU'],
        ]]),
    ]);
}

it('connects a team Contabo account with four encrypted credentials from the connect page', function () {
    fakeContaboApi();

    $this->actingAs($this->owner)->get('/servers/create/provider/contabo')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('servers/provider-connect')
            ->where('provider.key', 'contabo')
            ->where('provider.monthly', true)
            ->has('provider.fields', 4)
            ->where('oauth', false));

    $account = null;
    $this->actingAs($this->owner)->post('/servers/create/provider/contabo', CONTABO_FORM)->assertRedirect();

    $account = ProviderAccount::query()->sole();
    expect($account->type)->toBe(ProviderType::Contabo)
        ->and($account->team_id)->toBe($this->team->id)
        ->and($account->credentials)->toBe([
            'client_id' => 'INT-123', 'client_secret' => 'secret-1', 'api_user' => 'ops@example.com', 'api_password' => 'pw-1',
        ])
        ->and($account->getRawOriginal('credentials'))->not->toContain('secret-1');
});

it('requires every Contabo credential', function () {
    $this->actingAs($this->owner)->post('/servers/create/provider/contabo', ['name' => 'C', 'client_id' => 'x'])
        ->assertSessionHasErrors(['client_secret', 'api_user', 'api_password']);

    expect(ProviderAccount::query()->count())->toBe(0);
});

it('rejects Contabo credentials the API refuses', function () {
    fakeContaboApi(401);

    $this->actingAs($this->owner)->post("/teams/{$this->team->ulid}/providers", ['type' => 'contabo', ...CONTABO_FORM])
        ->assertSessionHasErrors(['token' => 'Contabo rejected those API credentials.']);

    expect(ProviderAccount::query()->count())->toBe(0);
});

it('lets super admins connect a platform Contabo account and enter its products', function () {
    fakeContaboApi();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->post('/admin/providers', ['type' => 'contabo', ...CONTABO_FORM])->assertRedirect()->assertSessionHasNoErrors();
    expect(ProviderAccount::query()->sole()->isPlatform())->toBeTrue();

    ProviderRegion::query()->create(['provider_type' => ProviderType::Contabo, 'slug' => 'EU', 'name' => 'European Union', 'available' => true]);
    ProviderRegion::query()->create(['provider_type' => ProviderType::Contabo, 'slug' => 'US-east', 'name' => 'United States (East)', 'available' => true]);

    $this->actingAs($admin)->post('/admin/providers/sizes', [
        'provider_type' => 'contabo', 'slug' => 'V91', 'name' => 'Cloud VPS 10', 'cpus' => 4, 'memory_gb' => 8,
        'disk_gb' => 75, 'price_monthly' => '4.5', 'currency' => 'EUR', 'regions' => ['EU', 'nowhere'],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $size = ProviderSize::query()->sole();
    expect($size->provider_type)->toBe(ProviderType::Contabo)
        ->and($size->memory_mb)->toBe(8192)
        ->and($size->price_monthly)->toBe('4.50')
        ->and($size->price_hourly)->toBe('0.00616')
        ->and($size->regions)->toBe(['EU'])
        ->and($size->available)->toBeTrue();

    $this->actingAs($admin)->get('/admin/providers')->assertInertia(fn (Assert $page) => $page
        ->where('manualSizes.0.type', 'contabo')
        ->has('manualSizes.0.regions', 2)
        ->where('manualSizes.0.sizes.0.slug', 'V91')
        ->where('types.2.value', 'contabo')
        ->has('types.2.fields', 4));

    $this->actingAs($admin)->post("/admin/providers/sizes/{$size->id}/hide")->assertRedirect();
    expect($size->fresh()->available)->toBeFalse();
});

it('only lets super admins edit products, and only for providers without a catalog API', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $payload = ['provider_type' => 'contabo', 'slug' => 'V91', 'name' => 'X', 'cpus' => 1, 'memory_gb' => 1, 'disk_gb' => 10, 'price_monthly' => 1, 'currency' => 'EUR', 'regions' => ['EU']];

    $this->actingAs($this->owner)->post('/admin/providers/sizes', $payload)->assertForbidden();
    $this->actingAs($admin)->post('/admin/providers/sizes', [...$payload, 'provider_type' => 'hetzner'])->assertSessionHasErrors('provider_type');

    $hetzner = ProviderSize::query()->create([
        'provider_type' => ProviderType::Hetzner, 'slug' => 'cx22', 'name' => 'cx22', 'cpus' => 2, 'memory_mb' => 4096, 'disk_gb' => 40,
        'price_hourly' => '0.006', 'price_monthly' => '4.00', 'currency' => 'EUR', 'regions' => ['fsn1'], 'available' => true,
    ]);
    $this->actingAs($admin)->post("/admin/providers/sizes/{$hetzner->id}/hide")->assertNotFound();
});

it('will not recreate a Contabo server, since that would order a second monthly contract', function () {
    $account = ProviderAccount::query()->create(['team_id' => $this->team->id, 'type' => ProviderType::Contabo, 'name' => 'C', 'credentials' => ['client_id' => 'x']]);
    $server = Server::factory()->for($this->team)->create([
        'mode' => ServerMode::OwnProvider, 'provider_type' => ProviderType::Contabo, 'provider_account_id' => $account->id,
        'provider_server_id' => '202001', 'status' => ServerStatus::Failed, 'provisioned_at' => null,
    ]);

    $this->actingAs($this->owner)->post("/servers/{$server->ulid}/recreate")
        ->assertSessionHasErrors('server');

    Http::assertNothingSent();
    expect($server->fresh()->provider_server_id)->toBe('202001');
});

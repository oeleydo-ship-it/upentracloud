<?php

declare(strict_types=1);

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Jobs\RefreshProviderTokens;
use App\Domains\Providers\Jobs\SyncProviderCatalog;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\OAuth\DigitalOceanOAuth;
use App\Domains\Providers\ProviderManager;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake([SyncProviderCatalog::class]);
    Date::setTestNow('2026-11-30 12:00:00');
    config(['services.digitalocean.client_id' => 'do-client', 'services.digitalocean.client_secret' => 'do-secret']);
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = $this->owner->personalTeam();
});

function fakeDigitalOceanTokens(array $tokenBody = []): void
{
    Http::fake([
        'cloud.digitalocean.com/v1/oauth/token*' => Http::response([
            'access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'token_type' => 'bearer',
            'expires_in' => 2592000, 'scope' => 'read write',
            'info' => ['name' => 'Jr Webpro', 'email' => 'jr@example.test', 'uuid' => 'u-1'],
            ...$tokenBody,
        ]),
        'api.digitalocean.com/v2/account' => Http::response(['account' => ['status' => 'active']]),
    ]);
}

function startOAuth($test): string
{
    $response = $test->actingAs($test->owner)->get('/providers/digitalocean/authorize')->assertRedirect();
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query['state'];
}

it('lists the providers Upentra can use, and the rest as coming soon', function () {
    ProviderAccount::query()->create(['team_id' => $this->team->id, 'type' => ProviderType::Hetzner, 'name' => 'H', 'credentials' => ['token' => 't']]);

    $this->actingAs($this->owner)->get('/servers/create/provider')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('servers/providers')
            ->where('providers.0', ['key' => 'digitalocean', 'name' => 'DigitalOcean', 'available' => true, 'accounts' => 0, 'connect' => 'oauth'])
            ->where('providers.1', ['key' => 'hetzner', 'name' => 'Hetzner Cloud', 'available' => true, 'accounts' => 1, 'connect' => 'token'])
            ->where('providers.2', ['key' => 'contabo', 'name' => 'Contabo', 'available' => true, 'accounts' => 0, 'connect' => 'token'])
            ->where('providers.3.key', 'vultr')
            ->where('providers.3.available', false)
            ->where('providers.3.connect', null)
            ->has('providers', 8)
            ->where('byo', ['available' => true, 'servers' => 0])
        );
});

it('offers only a token when no DigitalOcean OAuth app is set up', function () {
    config(['services.digitalocean.client_id' => null]);

    $this->actingAs($this->owner)->get('/servers/create/provider/digitalocean')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('servers/provider-connect')->where('oauth', false)->where('canManage', true));

    $this->actingAs($this->owner)->get('/providers/digitalocean/authorize')
        ->assertRedirect('/servers/create/provider/digitalocean');
});

it('sends the owner to DigitalOcean with a state tied to the session', function () {
    $response = $this->actingAs($this->owner)->get('/providers/digitalocean/authorize');

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith(DigitalOceanOAuth::AUTHORIZE_URL.'?')
        ->toContain('client_id=do-client')
        ->toContain('response_type=code')
        ->toContain('redirect_uri='.urlencode(route('providers.digitalocean.callback')));
    expect(session('provider_oauth.digitalocean.team_id'))->toBe($this->team->id);
});

it('connects the DigitalOcean account after the user approves', function () {
    fakeDigitalOceanTokens();
    $state = startOAuth($this);

    $response = $this->get("/providers/digitalocean/callback?code=abc&state={$state}");

    $account = ProviderAccount::query()->sole();
    $response->assertRedirect(route('servers.create', ['mode' => 'own_provider', 'account' => $account->ulid]));
    expect($account->team_id)->toBe($this->team->id)
        ->and($account->name)->toBe('DigitalOcean (Jr Webpro)')
        ->and($account->token())->toBe('access-1')
        ->and($account->credentials['refresh_token'])->toBe('refresh-1')
        ->and($account->credentials['expires_at'])->toBe('2026-12-30T12:00:00+00:00')
        ->and(DigitalOceanOAuth::isOAuth($account))->toBeTrue();

    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), DigitalOceanOAuth::TOKEN_URL)
        && str_contains($r->url(), 'grant_type=authorization_code')
        && str_contains($r->url(), 'code=abc')
        && str_contains($r->url(), 'client_secret=do-secret'));

    // The state is single use.
    $this->get("/providers/digitalocean/callback?code=abc&state={$state}")->assertRedirect('/servers/create/provider/digitalocean');
    expect(ProviderAccount::query()->count())->toBe(1);
});

it('updates the same account when the same DigitalOcean login is authorized again', function () {
    fakeDigitalOceanTokens();
    $this->get('/providers/digitalocean/callback?code=abc&state='.startOAuth($this));
    $this->get('/providers/digitalocean/callback?code=def&state='.startOAuth($this));

    expect(ProviderAccount::query()->count())->toBe(1);
});

it('refuses a callback with a wrong state, a cancelled approval or a rejected code', function () {
    Http::fake(['cloud.digitalocean.com/v1/oauth/token*' => Http::response(['error' => 'invalid_grant'], 401)]);
    startOAuth($this);
    $this->get('/providers/digitalocean/callback?code=abc&state=forged')->assertRedirect('/servers/create/provider/digitalocean');

    $state = startOAuth($this);
    $this->get("/providers/digitalocean/callback?error=access_denied&state={$state}")->assertRedirect('/servers/create/provider/digitalocean');

    $state = startOAuth($this);
    $this->get("/providers/digitalocean/callback?code=bad&state={$state}")->assertRedirect('/servers/create/provider/digitalocean');

    expect(ProviderAccount::query()->count())->toBe(0);
});

it('does not let members without provider rights connect accounts', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $developer = serverMember($server, TeamRole::Developer);

    $this->actingAs($developer)->get('/providers/digitalocean/authorize')->assertForbidden();
    $this->actingAs($developer)->post('/servers/create/provider/hetzner', ['name' => 'H', 'token' => 't'])->assertForbidden();
    $this->actingAs($developer)->get('/servers/create/provider/digitalocean')->assertForbidden();
});

it('connects Hetzner with a pasted token and sends the user on to create a server', function () {
    Http::fake(['api.hetzner.cloud/v1/*' => Http::response(['servers' => [], 'meta' => []])]);

    $response = $this->actingAs($this->owner)->post('/servers/create/provider/hetzner', ['name' => 'My Hetzner', 'token' => 'hz-token']);

    $account = ProviderAccount::query()->sole();
    $response->assertRedirect(route('servers.create', ['mode' => 'own_provider', 'account' => $account->ulid]));
    expect($account->type)->toBe(ProviderType::Hetzner)->and($account->token())->toBe('hz-token');
});

it('renews an OAuth token close to expiry before using it, and leaves pasted tokens alone', function () {
    Http::fake(['cloud.digitalocean.com/v1/oauth/token*' => Http::response([
        'access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 2592000,
    ])]);

    $oauth = ProviderAccount::query()->create(['team_id' => $this->team->id, 'type' => ProviderType::DigitalOcean, 'name' => 'DO', 'credentials' => [
        'token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_at' => '2026-12-02T12:00:00+00:00', 'oauth' => 'digitalocean',
    ]]);
    $pasted = ProviderAccount::query()->create(['team_id' => $this->team->id, 'type' => ProviderType::DigitalOcean, 'name' => 'Pasted', 'credentials' => ['token' => 'dop_v1']]);

    app(ProviderManager::class)->for($oauth);
    app(ProviderManager::class)->for($pasted);

    expect($oauth->fresh()->token())->toBe('access-2')
        ->and($oauth->fresh()->credentials['refresh_token'])->toBe('refresh-2')
        ->and($pasted->fresh()->token())->toBe('dop_v1');
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'grant_type=refresh_token') && str_contains($r->url(), 'refresh_token=refresh-1'));

    // Fresh tokens are not refreshed again by the daily job.
    app()->call([new RefreshProviderTokens, 'handle']);
    Http::assertSentCount(1);
});

it('lets a super admin store the OAuth app, keeping the secret encrypted', function () {
    $admin = User::factory()->superAdmin()->withPersonalTeam()->create();

    $this->actingAs($admin)->put('/admin/settings/provider-oauth', [
        'digitalocean_client_id' => 'admin-client',
        'digitalocean_client_secret' => 'admin-secret-value',
    ])->assertRedirect();

    $settings = app(PlatformSettings::class);
    $stored = $settings->get(PlatformSettingKey::DigitalOceanOAuthClientSecret);
    expect($stored)->not->toBe('admin-secret-value')
        ->and(Crypt::decryptString($stored))->toBe('admin-secret-value')
        ->and(app(DigitalOceanOAuth::class)->clientId())->toBe('admin-client')
        ->and(app(DigitalOceanOAuth::class)->clientSecret())->toBe('admin-secret-value');

    $this->actingAs($admin)->get('/admin/settings')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('providerOAuth.digitalocean_client_id', 'admin-client')
            ->where('providerOAuth.has_digitalocean_client_secret', true)
            ->where('providerOAuth.digitalocean_configured', true)
            ->missing('providerOAuth.digitalocean_client_secret'));

    $this->actingAs($this->owner)->put('/admin/settings/provider-oauth', ['digitalocean_client_id' => 'x'])->assertForbidden();
});

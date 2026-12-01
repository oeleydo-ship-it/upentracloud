<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Drivers\CloudflareDns;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\CloudflareConfig;
use App\Domains\Domains\Services\OriginCertificate;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Models\PlatformSetting;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;

const CF_ZONE = '0123456789abcdef0123456789abcdef';

/** Cloudflare answering for the zone example.com, which holds apps.example.com. */
function fakeCloudflareZone(): void
{
    Http::fake([
        'api.cloudflare.com/client/v4/zones?name=apps.example.com' => Http::response(['success' => true, 'result' => []]),
        'api.cloudflare.com/client/v4/zones?name=example.com' => Http::response(['success' => true, 'result' => [['id' => CF_ZONE, 'name' => 'example.com']]]),
        'api.cloudflare.com/client/v4/zones/'.CF_ZONE => Http::response(['success' => true, 'result' => ['id' => CF_ZONE, 'name' => 'example.com']]),
        'api.cloudflare.com/client/v4/zones/'.CF_ZONE.'/dns_records?*' => Http::response(['success' => true, 'result' => []]),
        'api.cloudflare.com/client/v4/zones/'.CF_ZONE.'/dns_records' => Http::response(['success' => true, 'result' => ['id' => 'rec1']]),
    ]);
}

/** Cloudflare set up in Super Admin, as if saved earlier. */
function cloudflareSettings(bool $proxied = false): void
{
    $admin = User::factory()->superAdmin()->create();
    $settings = app(PlatformSettings::class);
    $settings->set(PlatformSettingKey::CloudflareBaseDomain, 'apps.example.com', $admin);
    $settings->set(PlatformSettingKey::CloudflareApiToken, Crypt::encryptString('cf-secret-token'), $admin);
    $settings->set(PlatformSettingKey::CloudflareZoneId, CF_ZONE, $admin);
    $settings->set(PlatformSettingKey::CloudflareProxied, $proxied, $admin);
}

function createShop(User $owner, Server $server): void
{
    test()->actingAs($owner)->post('/apps', ['name' => 'shop', 'server' => $server->ulid, 'type' => 'static', 'branch' => 'main', 'repository_url' => 'https://github.com/acme/shop.git'])
        ->assertSessionHasNoErrors()->assertRedirect();
}

it('saves Cloudflare from Super Admin, finds the zone and keeps the token encrypted and hidden', function () {
    fakeCloudflareZone();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings/cloudflare', ['base_domain' => 'Apps.Example.com', 'api_token' => 'cf-secret-token', 'zone_id' => '', 'proxied' => false])
        ->assertSessionHasNoErrors()->assertRedirect();

    $cloudflare = app(CloudflareConfig::class);
    expect($cloudflare->configured())->toBeTrue()
        ->and($cloudflare->baseDomain())->toBe('apps.example.com')
        ->and($cloudflare->zoneId())->toBe(CF_ZONE)
        ->and($cloudflare->token())->toBe('cf-secret-token')
        ->and(json_encode(PlatformSetting::query()->findOrFail(PlatformSettingKey::CloudflareApiToken->value)->value))->not->toContain('cf-secret-token')
        ->and(app(DnsProvider::class))->toBeInstanceOf(CloudflareDns::class);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer cf-secret-token') && str_contains($r->url(), 'name=example.com'));

    $page = $this->actingAs($admin)->get('/admin/settings')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('cloudflare.base_domain', 'apps.example.com')
        ->where('cloudflare.zone_id', CF_ZONE)
        ->where('cloudflare.has_api_token', true)
        ->where('cloudflare.configured', true));
    expect($page->getContent())->not->toContain('cf-secret-token');
});

it('keeps the saved token when saving without one', function () {
    fakeCloudflareZone();
    cloudflareSettings();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings/cloudflare', ['base_domain' => 'apps.example.com', 'api_token' => '', 'zone_id' => CF_ZONE, 'proxied' => true])
        ->assertSessionHasNoErrors();

    expect(app(CloudflareConfig::class)->token())->toBe('cf-secret-token')
        ->and(app(CloudflareConfig::class)->proxied())->toBeTrue();
});

it('refuses a token Cloudflare rejects and saves nothing', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'Authentication error']]], 403)]);
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings/cloudflare', ['base_domain' => 'apps.example.com', 'api_token' => 'bad', 'proxied' => false])
        ->assertSessionHasErrors('api_token');

    expect(app(CloudflareConfig::class)->fromSettings())->toBeFalse();
});

it('tests the connection without saving, and warns about Universal SSL for nested proxied domains', function () {
    fakeCloudflareZone();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->post('/admin/settings/cloudflare/test', ['base_domain' => 'apps.example.com', 'api_token' => 'cf-secret-token', 'zone_id' => CF_ZONE, 'proxied' => true])
        ->assertSessionHasNoErrors();

    $toast = session(SessionKey::FLASH_DATA)['toast'];
    expect($toast['type'])->toBe('warning')
        ->and($toast['message'])->toContain('Connected to the Cloudflare zone example.com')->toContain('Advanced Certificate Manager');

    expect(app(CloudflareConfig::class)->fromSettings())->toBeFalse();
});

it('rejects a base domain outside the zone', function () {
    Http::fake(['api.cloudflare.com/client/v4/zones/'.CF_ZONE => Http::response(['success' => true, 'result' => ['id' => CF_ZONE, 'name' => 'other.com']])]);
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->post('/admin/settings/cloudflare/test', ['base_domain' => 'apps.example.com', 'api_token' => 't', 'zone_id' => CF_ZONE, 'proxied' => false])
        ->assertSessionHasErrors(['zone_id' => "apps.example.com isn't in the Cloudflare zone other.com."]);
});

it('keeps Cloudflare settings for super admins only', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->put('/admin/settings/cloudflare', ['base_domain' => 'apps.example.com', 'api_token' => 't', 'proxied' => false])->assertForbidden();
    $this->actingAs($user)->post('/admin/settings/cloudflare/test', ['base_domain' => 'apps.example.com', 'api_token' => 't', 'proxied' => false])->assertForbidden();
    $this->actingAs($user)->post('/admin/settings/cloudflare/origin-certificate')->assertForbidden();
});

it('turns Cloudflare off with an empty base domain', function () {
    cloudflareSettings();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put('/admin/settings/cloudflare', ['base_domain' => '', 'proxied' => false])->assertSessionHasNoErrors()->assertSessionHas('inertia.flash_data.toast.message', 'Cloudflare turned off. New apps get a sslip.io address.');

    expect(app(CloudflareConfig::class)->fromSettings())->toBeFalse()
        ->and(app(CloudflareConfig::class)->token())->toBe('');
});

it('gives new apps an address under the Cloudflare base domain with an A record to the server', function () {
    fakeCloudflareZone();
    FakeSshService::install();
    cloudflareSettings();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'ipv4' => '203.0.113.10']);

    createShop($owner, $server);

    $domain = Domain::withoutTeamScope()->where('kind', 'platform')->sole();
    expect($domain->hostname)->toMatch('/^shop-[a-z0-9]{6}\.apps\.example\.com$/')
        ->and($domain->certificate_status)->toBe('none'); // DNS-only: Let's Encrypt after the first deploy
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/zones/'.CF_ZONE.'/dns_records')
        && $r['type'] === 'A' && $r['name'] === $domain->hostname && $r['content'] === '203.0.113.10' && $r['proxied'] === false
        && $r->hasHeader('Authorization', 'Bearer cf-secret-token'));
});

it('proxies new apps once an origin certificate for the base domain exists', function () {
    fakeCloudflareZone();
    FakeSshService::install();
    cloudflareSettings(proxied: true);
    app(OriginCertificate::class)->store("-----BEGIN CERTIFICATE-----\nO\n-----END CERTIFICATE-----\n", "-----BEGIN PRIVATE KEY-----\nK\n-----END PRIVATE KEY-----\n");
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    createShop($owner, $server);

    expect(Domain::withoutTeamScope()->where('kind', 'platform')->sole()->certificate_status)->toBe('cloudflare');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['proxied'] === true);
});

it('ignores an origin certificate issued for another base domain', function () {
    cloudflareSettings(proxied: true);
    PlatformSetting::query()->create(['key' => OriginCertificate::SETTING, 'value' => ['certificate' => 'C', 'key' => encrypt('K', false), 'domain' => 'old.example.net']]);

    expect(app(OriginCertificate::class)->current())->toBeNull()
        ->and(app(OriginCertificate::class)->enabled())->toBeFalse();
});

it('keeps sslip.io when Cloudflare is not configured, with no DNS record', function () {
    config(['domains.sslip' => true]);
    $dns = FakeDns::install();
    FakeSshService::install();
    Http::fake();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'ipv4' => '142.93.213.161']);

    createShop($owner, $server);

    expect(Domain::withoutTeamScope()->where('kind', 'platform')->sole()->hostname)->toMatch('/^shop-[a-z0-9]{6}\.142-93-213-161\.sslip\.io$/')
        ->and($dns->records)->toBe([]);
    Http::assertNothingSent();
});

it('deletes the A record with the app, but never touches Cloudflare for sslip.io addresses', function () {
    $dns = FakeDns::install();
    FakeSshService::install();
    $app = Application::factory()->create();
    foreach (['shop-abc123.apps.example.com', 'old-abc123.1-2-3-4.sslip.io'] as $hostname) {
        Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => $hostname, 'kind' => 'platform', 'verified_at' => now(), 'certificate_status' => 'none']);
    }
    $dns->records = ['shop-abc123.apps.example.com' => '1.2.3.4', 'old-abc123.1-2-3-4.sslip.io' => 'sentinel'];

    app(DeleteApplication::class)->handle($app, User::factory()->create());

    expect($dns->records)->toBe(['old-abc123.1-2-3-4.sslip.io' => 'sentinel']);
});

it('re-points free addresses when the app moves server or the server gets a new IP', function () {
    $dns = FakeDns::install();
    $app = Application::factory()->create();
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop-abc123.apps.example.com', 'kind' => 'platform', 'verified_at' => now(), 'certificate_status' => 'cloudflare']);
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop-abc123.1-2-3-4.sslip.io', 'kind' => 'platform', 'verified_at' => now(), 'certificate_status' => 'none']);
    $other = Server::factory()->ready()->create(['team_id' => $app->team_id, 'ipv4' => '198.51.100.7']);

    $app->forceFill(['server_id' => $other->id])->save();
    expect($dns->records)->toBe(['shop-abc123.apps.example.com' => '198.51.100.7'])
        ->and($dns->proxied)->toBe(['shop-abc123.apps.example.com' => true]);

    $other->forceFill(['ipv4' => '198.51.100.8'])->save();
    expect($dns->records)->toBe(['shop-abc123.apps.example.com' => '198.51.100.8']);
});

it('does not let customers add a domain under the Cloudflare base domain', function () {
    cloudflareSettings();
    $app = Application::factory()->create();
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    $this->actingAs($owner)->post("/apps/{$app->ulid}/domains", ['hostname' => 'evil.apps.example.com'])
        ->assertSessionHasErrors(['hostname' => 'That address belongs to Upentra. Use your own domain.']);
});

<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Domains\Drivers\CloudflareDns;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\OriginCertificate;
use App\Domains\Platform\Models\PlatformSetting;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['domains.platform_domain' => 'upentra.test', 'domains.cloudflare' => ['token' => 'cf-token', 'zone_id' => 'zone123', 'proxy' => true]]);
});

/** A stored origin certificate, as if issued earlier. */
function storedOrigin(): void
{
    app(OriginCertificate::class)->store("-----BEGIN CERTIFICATE-----\nORIGIN\n-----END CERTIFICATE-----\n", "-----BEGIN PRIVATE KEY-----\nSECRET-KEY\n-----END PRIVATE KEY-----\n");
}

it('asks Cloudflare for an origin certificate covering every free address and keeps the key encrypted', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/certificates' => Http::response(['success' => true, 'result' => ['certificate' => "-----BEGIN CERTIFICATE-----\nFROM-CF\n-----END CERTIFICATE-----\n"]]),
        'api.cloudflare.com/client/v4/zones/zone123/settings/ssl' => Http::response(['success' => true, 'result' => ['value' => 'strict']]),
    ]);

    $origin = app(OriginCertificate::class)->issue();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/certificates')
        && $r->hasHeader('Authorization', 'Bearer cf-token')
        && $r['hostnames'] === ['*.upentra.test', 'upentra.test']
        && $r['request_type'] === 'origin-rsa' && $r['requested_validity'] === 5475
        && str_contains($r['csr'], 'BEGIN CERTIFICATE REQUEST'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/zones/zone123/settings/ssl') && $r['value'] === 'strict');

    $stored = json_encode(PlatformSetting::query()->findOrFail(OriginCertificate::SETTING)->value);
    expect($origin['certificate'])->toContain('FROM-CF')
        ->and($origin['key'])->toContain('PRIVATE KEY')
        ->and($stored)->not->toContain('PRIVATE KEY')
        ->and(app(OriginCertificate::class)->current())->toBe($origin);
});

it('sends proxied A records to Cloudflare', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/zones/zone123/dns_records?*' => Http::response(['success' => true, 'result' => []]),
        'api.cloudflare.com/client/v4/zones/zone123/dns_records' => Http::response(['success' => true, 'result' => ['id' => 'r1']]),
    ]);

    (new CloudflareDns('cf-token', 'zone123'))->upsertA('shop-abc123.upentra.test', '203.0.113.10', proxied: true);

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['proxied'] === true);
});

it('gives new apps a proxied free address served with the origin certificate, not Let\'s Encrypt', function () {
    $dns = FakeDns::install();
    FakeSshService::install();
    Queue::fake([IssueCertificate::class]);
    storedOrigin();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($owner)->post('/apps', ['name' => 'shop', 'server' => $server->ulid, 'type' => 'static', 'branch' => 'main', 'repository_url' => 'https://github.com/acme/shop.git'])
        ->assertRedirect();

    $domain = Domain::withoutTeamScope()->where('kind', 'platform')->sole();
    expect($domain->certificate_status)->toBe('cloudflare')
        ->and($dns->proxied)->toBe([$domain->hostname => true]);
    Queue::assertNotPushed(IssueCertificate::class);
});

it('keeps the old behaviour when the Cloudflare proxy is off or no origin certificate exists yet', function () {
    $dns = FakeDns::install();
    FakeSshService::install();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id]);

    $this->actingAs($owner)->post('/apps', ['name' => 'shop', 'server' => $server->ulid, 'type' => 'static', 'branch' => 'main', 'repository_url' => 'https://github.com/acme/shop.git']);

    $domain = Domain::withoutTeamScope()->where('kind', 'platform')->sole();
    expect($domain->certificate_status)->toBe('none')
        ->and($dns->proxied)->toBe([$domain->hostname => false]);
});

it('serves origin-certificate hostnames over HTTPS and redirects their plain HTTP', function () {
    $config = NginxSite::render(['slug' => 'shop', 'mode' => 'proxy', 'serverNames' => ['shop.upentra.internal', 'shop-abc123.upentra.test'], 'origin' => ['shop-abc123.upentra.test']]);

    expect($config)->toContain("server_name shop-abc123.upentra.test;\n    ssl_certificate /etc/upentra/certs/cloudflare-origin.pem;\n    ssl_certificate_key /etc/upentra/certs/cloudflare-origin.key;")
        ->toContain("server_name shop-abc123.upentra.test;\n\n")
        ->toContain('return 301 https://$host$request_uri;')
        ->not->toContain('/etc/letsencrypt/live/shop-abc123');
});

it('installs the origin certificate with the site, root-only key, never printed', function () {
    storedOrigin();
    $app = Application::factory()->create(['slug' => 'shop']);
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop-abc123.upentra.test', 'kind' => 'platform', 'verified_at' => now(), 'certificate_status' => 'cloudflare']);

    $data = app(SiteConfig::class)->installData($app, AppType::Static, null, null);
    $script = app(ScriptRenderer::class)->render('deploy.install-site', $data);

    expect($data['config'])->toContain('/etc/upentra/certs/cloudflare-origin.pem')
        ->and($script)->toContain('install -m 600 -o root -g root "$key_tmp" /etc/upentra/certs/cloudflare-origin.key')
        ->toContain(base64_encode("-----BEGIN PRIVATE KEY-----\nSECRET-KEY\n-----END PRIVATE KEY-----\n"))
        ->not->toContain('SECRET-KEY')
        ->not->toMatch('/echo .*\$key/');
});

it('moves existing free addresses behind the proxy and refreshes their sites', function () {
    $dns = FakeDns::install();
    $ssh = FakeSshService::install();
    Http::fake([
        'api.cloudflare.com/client/v4/certificates' => Http::response(['success' => true, 'result' => ['certificate' => "-----BEGIN CERTIFICATE-----\nCF\n-----END CERTIFICATE-----\n"]]),
        'api.cloudflare.com/client/v4/zones/zone123/settings/ssl' => Http::response(['success' => true, 'result' => ['value' => 'strict']]),
    ]);
    $app = Application::factory()->create(['slug' => 'shop']);
    Deployment::factory()->create(['application_id' => $app->id])->forceFill(['status' => DeploymentStatus::Completed])->save();
    $domain = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop-abc123.upentra.test', 'kind' => 'platform', 'verified_at' => now(), 'certificate_status' => 'issued']);

    $this->artisan('domains:use-cloudflare-proxy')->expectsOutputToContain('1 free address moved behind Cloudflare.')->assertSuccessful();

    expect($domain->fresh()->certificate_status)->toBe('cloudflare')
        ->and($dns->proxied)->toBe(['shop-abc123.upentra.test' => true])
        ->and(collect($ssh->scripts)->pluck('script')->implode("\n"))->toContain('/etc/upentra/certs/cloudflare-origin.pem');
    $this->artisan('domains:use-cloudflare-proxy')->expectsOutputToContain('0 free addresses moved behind Cloudflare.')->assertSuccessful();
});

it('shows free addresses behind Cloudflare as HTTPS', function () {
    $app = Application::factory()->create();
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop-abc123.upentra.test', 'kind' => 'platform', 'verified_at' => now(), 'certificate_status' => 'cloudflare']);

    expect(app(ApplicationPresenter::class)->summary($app->fresh())['url'])->toBe('https://shop-abc123.upentra.test');
});

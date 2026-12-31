<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Drivers\CloudflareDns;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\FakeDnsResolver;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['domains.platform_domain' => 'upentra.test']);
    $this->dns = FakeDns::install();
    $this->resolver = FakeDnsResolver::install();
    $this->ssh = FakeSshService::install();
});

function domainOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

function deployedApp(array $attributes = []): Application
{
    $app = Application::factory()->create($attributes);
    Deployment::factory()->create(['application_id' => $app->id])->forceFill(['status' => DeploymentStatus::Completed])->save();

    return $app;
}

it('gives every new app a platform address with an A record to its server', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'ipv4' => '203.0.113.10']);

    $this->actingAs($owner)->post('/apps', [
        'name' => 'shop', 'server' => $server->ulid, 'type' => 'auto', 'database' => 'mysql', 'branch' => 'main',
        'repository_url' => 'https://github.com/acme/shop.git',
    ])->assertRedirect();

    $domain = Domain::withoutTeamScope()->sole();
    $app = Application::withoutTeamScope()->sole();
    expect($domain->kind)->toBe('platform')
        ->and($domain->hostname)->toBe('shop-'.strtolower(substr($app->ulid, -6)).'.upentra.test')
        ->and($domain->verified_at)->not->toBeNull()
        ->and($this->dns->records)->toBe([$domain->hostname => '203.0.113.10']);
});

it('keeps platform labels within the DNS limit', function () {
    $app = Application::factory()->create(['slug' => str_repeat('a', 50).'-'.str_repeat('b', 9), 'name' => 'long']);

    $domain = app(CreatePlatformDomain::class)->handle($app);

    expect(strlen(explode('.', $domain->hostname)[0]))->toBeLessThanOrEqual(63)
        ->and($domain->hostname)->not->toContain('-.')
        ->and($domain->hostname)->toEndWith('.upentra.test');
});

it('adds a custom domain waiting for verification', function () {
    $app = Application::factory()->create();

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains", ['hostname' => 'Shop.Example.COM.'])->assertRedirect();

    $domain = Domain::withoutTeamScope()->where('kind', 'custom')->sole();
    expect($domain->hostname)->toBe('shop.example.com')
        ->and($domain->verified_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'domain.added')->exists())->toBeTrue();
});

it('rejects hostnames that are not public domain names', function (string $hostname) {
    $app = Application::factory()->create();

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains", ['hostname' => $hostname])->assertSessionHasErrors('hostname');
    expect(Domain::withoutTeamScope()->where('kind', 'custom')->exists())->toBeFalse();
})->with([
    'single label' => ['localhost'],
    'leading dash' => ['-bad.example.com'],
    'empty label' => ['a..example.com'],
    'url' => ['http://example.com'],
    'path' => ['example.com/admin'],
    'ip address' => ['203.0.113.10'],
    'wildcard' => ['*.example.com'],
    'nginx injection' => ['example.com; include /etc/passwd'],
    'platform subdomain' => ['someone-abc123.upentra.test'],
    'platform apex' => ['upentra.test'],
    'internal name' => ['shop.upentra.internal'],
]);

it('refuses a hostname another app has verified', function () {
    $taken = Application::factory()->create();
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $taken->team_id, 'application_id' => $taken->id, 'hostname' => 'shop.example.com', 'kind' => 'custom', 'verified_at' => now()]);
    $app = Application::factory()->create();

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains", ['hostname' => 'shop.example.com'])
        ->assertSessionHasErrors(['hostname' => 'This domain is already connected to an app.']);
});

it('verifies a domain whose A record points at the server and refreshes nginx', function () {
    $app = deployedApp();
    $ip = Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4');
    $domain = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);
    $this->resolver->set('shop.example.com', ['198.51.100.1', $ip]);

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains/{$domain->ulid}/verify")->assertRedirect();

    expect($domain->fresh()->verified_at)->not->toBeNull()->and($domain->fresh()->failure_reason)->toBeNull()
        ->and(AuditLog::query()->where('action', 'domain.verified')->exists())->toBeTrue();
    $this->ssh->assertRanScriptContaining('shop.example.com;');
});

it('explains what to fix when the A record is wrong or missing', function (array $records, string $found) {
    $app = Application::factory()->create();
    $ip = Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4');
    $domain = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);
    $this->resolver->set('shop.example.com', $records);

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains/{$domain->ulid}/verify")
        ->assertSessionHasErrors(['hostname' => "shop.example.com {$found}. Add an A record for shop.example.com pointing to {$ip}, then verify again."]);
    expect($domain->fresh()->verified_at)->toBeNull();
})->with([
    'wrong' => [['198.51.100.1'], 'points to 198.51.100.1'],
    'missing' => [[], "doesn't have an A record yet"],
]);

it('only serves verified domains', function () {
    $app = deployedApp(['slug' => 'shop']);
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'pending.example.com', 'kind' => 'custom']);
    $verified = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'live.example.com', 'kind' => 'custom']);
    $this->resolver->set('live.example.com', [Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4')]);

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains/{$verified->ulid}/verify");

    $this->ssh->assertRanScriptContaining('server_name shop.upentra.internal live.example.com;');
});

it('removes a custom domain and its certificate', function () {
    $app = deployedApp();
    $domain = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom', 'verified_at' => now(), 'certificate_status' => 'issued']);

    $this->actingAs(domainOwner($app))->delete("/apps/{$app->ulid}/domains/{$domain->ulid}")->assertRedirect();

    expect(Domain::withoutTeamScope()->whereKey($domain->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'domain.removed')->exists())->toBeTrue();
    $this->ssh->assertRanScriptContaining("certbot delete --cert-name 'shop.example.com' --non-interactive");
});

it('keeps the free platform address', function () {
    $app = Application::factory()->create();
    $platform = app(CreatePlatformDomain::class)->handle($app);

    $this->actingAs(domainOwner($app))->delete("/apps/{$app->ulid}/domains/{$platform->ulid}")
        ->assertSessionHasErrors(['hostname' => "The free address can't be removed."]);
    expect($platform->fresh())->not->toBeNull();
});

it('limits domain changes to members who manage domains', function () {
    $app = Application::factory()->create();
    $viewer = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $app->team_id])->save();
    $stranger = User::factory()->withPersonalTeam()->create();
    $other = Application::factory()->create();
    $otherDomain = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $other->team_id, 'application_id' => $other->id, 'hostname' => 'other.example.com', 'kind' => 'custom']);

    $this->actingAs($viewer)->post("/apps/{$app->ulid}/domains", ['hostname' => 'a.example.com'])->assertForbidden();
    $this->actingAs($stranger)->post("/apps/{$app->ulid}/domains", ['hostname' => 'a.example.com'])->assertNotFound();
    $this->actingAs(domainOwner($app))->delete("/apps/{$app->ulid}/domains/{$otherDomain->ulid}")->assertNotFound();
});

it('uses Cloudflare only when a token is configured', function () {
    app()->forgetInstance(DnsProvider::class);
    config(['domains.dns_driver' => 'fake']);
    expect(app(DnsProvider::class))->toBeInstanceOf(FakeDns::class);

    app()->forgetInstance(DnsProvider::class);
    config(['domains.dns_driver' => 'cloudflare', 'domains.cloudflare.token' => 't', 'domains.cloudflare.zone_id' => 'z']);
    expect(app(DnsProvider::class))->toBeInstanceOf(CloudflareDns::class);
});

it('lets the real owner take over a hostname someone else claimed but never verified', function () {
    $squatter = Application::factory()->create();
    $claim = Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $squatter->team_id, 'application_id' => $squatter->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);
    $app = Application::factory()->create();

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains", ['hostname' => 'shop.example.com'])->assertSessionHasNoErrors();

    $domain = Domain::withoutTeamScope()->where('hostname', 'shop.example.com')->sole();
    expect($domain->application_id)->toBe($app->id)
        ->and($domain->id)->not->toBe($claim->id)
        ->and(AuditLog::query()->where('action', 'domain.claim_replaced')->exists())->toBeTrue();
});

it('still refuses adding the same hostname twice to one app', function () {
    $app = Application::factory()->create();
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id, 'hostname' => 'shop.example.com', 'kind' => 'custom']);

    $this->actingAs(domainOwner($app))->post("/apps/{$app->ulid}/domains", ['hostname' => 'shop.example.com'])
        ->assertSessionHasErrors(['hostname' => 'This app already has that domain.']);
});

it('renders the dedicated domain management page with live DNS records', function () {
    $app = Application::factory()->create();
    $domain = Domain::query()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'hostname' => 'shop.example.com',
        'kind' => 'custom',
        'verified_at' => now(),
    ]);

    $this->resolver->setRecords('shop.example.com', [
        'A' => [$app->server->ipv4],
        'AAAA' => ['2001:db8::1'],
        'CNAME' => [],
        'TXT' => ['v=spf1 ~all'],
        'NS' => ['ns1.example.com'],
    ]);

    $this->actingAs(domainOwner($app))
        ->get("/domains/{$domain->ulid}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('domains/show')
            ->where('domain.hostname', 'shop.example.com')
            ->where('application.ulid', $app->ulid)
            ->where('dnsRecords.A', [$app->server->ipv4])
            ->where('dnsRecords.AAAA', ['2001:db8::1'])
            ->where('dnsRecords.TXT', ['v=spf1 ~all'])
            ->where('dnsRecords.NS', ['ns1.example.com'])
        );

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)->get("/domains/{$domain->ulid}")->assertNotFound();
});

it('returns live DNS records, HTTP/HTTPS status, and port 80/443 connectivity on test', function () {
    $app = Application::factory()->create();
    $ip = Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4');
    $domain = Domain::query()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'hostname' => 'shop.example.com',
        'kind' => 'custom',
    ]);

    $this->resolver->setRecords('shop.example.com', [
        'A' => [$ip],
        'AAAA' => ['2001:db8::1'],
        'NS' => ['ns1.example.com'],
    ]);

    Http::fake([
        'http://shop.example.com*' => Http::response('OK', 200),
        'https://shop.example.com*' => Http::response('OK', 200),
    ]);

    $this->actingAs(domainOwner($app))
        ->postJson("/apps/{$app->ulid}/domains/{$domain->ulid}/test")
        ->assertOk()
        ->assertJson([
            'dnsResolvedIp' => $ip,
            'serverIp' => $ip,
            'matchesServer' => true,
            'httpStatus' => 200,
            'httpsStatus' => 200,
            'port80Open' => true,
            'port443Open' => true,
            'records' => [
                'A' => [$ip],
                'AAAA' => ['2001:db8::1'],
                'CNAME' => [],
                'TXT' => [],
                'NS' => ['ns1.example.com'],
            ],
        ]);
});

it('sets a verified domain as primary and restores platform primary on removal', function () {
    $app = deployedApp();
    $platform = app(CreatePlatformDomain::class)->handle($app);
    $custom = Domain::query()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'hostname' => 'shop.example.com',
        'kind' => 'custom',
        'verified_at' => now(),
    ]);

    expect($platform->fresh()->is_primary)->toBeTrue();

    $this->actingAs(domainOwner($app))
        ->post("/apps/{$app->ulid}/domains/{$custom->ulid}/primary")
        ->assertRedirect();

    expect($custom->fresh()->is_primary)->toBeTrue()
        ->and($platform->fresh()->is_primary)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'domain.primary_set')->exists())->toBeTrue();

    $this->actingAs(domainOwner($app))
        ->delete("/apps/{$app->ulid}/domains/{$custom->ulid}", ['redirect_to_index' => true])
        ->assertRedirect(route('domains.index'));

    expect($platform->fresh()->is_primary)->toBeTrue();
});

it('refuses setting an unverified domain as primary', function () {
    $app = Application::factory()->create();
    $unverified = Domain::query()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'hostname' => 'pending.example.com',
        'kind' => 'custom',
    ]);

    $this->actingAs(domainOwner($app))
        ->post("/apps/{$app->ulid}/domains/{$unverified->ulid}/primary")
        ->assertSessionHasErrors('hostname');

    expect($unverified->fresh()->is_primary)->toBeFalse();
});

it('toggles force HTTPS from the domain page', function () {
    $app = deployedApp(['force_https' => true]);
    $domain = Domain::query()->forceCreate([
        'ulid' => (string) Str::ulid(),
        'team_id' => $app->team_id,
        'application_id' => $app->id,
        'hostname' => 'shop.example.com',
        'kind' => 'custom',
        'verified_at' => now(),
    ]);

    $this->actingAs(domainOwner($app))
        ->post("/apps/{$app->ulid}/domains/{$domain->ulid}/force-https", ['force_https' => false])
        ->assertRedirect();

    expect($app->fresh()->force_https)->toBeFalse();
});

<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Presenters\ApplicationPresenter;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Actions\VerifyDomain;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\FakeDnsResolver;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Domains\Support\CloudflareNetwork;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** What crm.renewalclerk.com resolves to with Cloudflare's proxy (orange cloud) on. */
const CF_PROXY_IPS = ['172.67.134.245', '104.21.25.252'];

beforeEach(function () {
    config(['domains.acme_email' => 'ssl@upentra.test']);
    FakeDns::install();
    $this->resolver = FakeDnsResolver::install();
    $this->ssh = FakeSshService::install();
});

function cfApp(): Application
{
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'crm']);
    Deployment::factory()->create(['application_id' => $app->id])->forceFill(['status' => DeploymentStatus::Completed])->save();

    return $app;
}

function cfDomain(Application $app, array $attributes = []): Domain
{
    return Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id,
        'hostname' => 'crm.example.com', 'kind' => 'custom', ...$attributes]);
}

function cfOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

it('knows Cloudflare\'s published proxy ranges', function () {
    expect(CloudflareNetwork::contains('172.67.134.245'))->toBeTrue()
        ->and(CloudflareNetwork::contains('104.21.25.252'))->toBeTrue()
        ->and(CloudflareNetwork::contains('2606:4700:3030::6815:19fc'))->toBeTrue()
        ->and(CloudflareNetwork::contains('203.0.113.10'))->toBeFalse()
        ->and(CloudflareNetwork::contains('not-an-ip'))->toBeFalse()
        ->and(CloudflareNetwork::proxies(CF_PROXY_IPS))->toBeTrue()
        ->and(CloudflareNetwork::proxies([]))->toBeFalse()
        ->and(CloudflareNetwork::proxies(['172.67.134.245', '203.0.113.10']))->toBeFalse();
});

it('verifies a Cloudflare-proxied domain by fetching a challenge through the proxy', function () {
    Bus::fake([IssueCertificate::class]);
    $app = cfApp();
    $domain = cfDomain($app);
    $this->resolver->set('crm.example.com', CF_PROXY_IPS);
    Http::fake(function (Request $request) {
        preg_match('#/\.well-known/acme-challenge/upentra-([a-z0-9]+)$#', $request->url(), $m);

        return str_starts_with($request->url(), 'http://crm.example.com/') && $m !== []
            ? Http::response($m[1]."\n", 200)
            : Http::response('nope', 404);
    });

    $this->actingAs(cfOwner($app))->post("/apps/{$app->ulid}/domains/{$domain->ulid}/verify")->assertSessionHasNoErrors();

    $domain->refresh();
    expect($domain->verified_at)->not->toBeNull()
        ->and($domain->behind_cloudflare)->toBeTrue()
        ->and($domain->failure_reason)->toBeNull()
        ->and($domain->verification_token)->toMatch('/^[a-z0-9]{32}$/');
    // The token is served by a temporary port-80 server for the hostname, then removed.
    $this->ssh->assertRanScriptContaining("/var/www/letsencrypt/.well-known/acme-challenge/upentra-{$domain->verification_token}");
    $this->ssh->assertRanScriptContaining('/etc/nginx/sites-enabled/upentra-challenge-crm.example.com.conf');
    $this->ssh->assertRanScriptContaining("rm -f '/etc/nginx/sites-enabled/upentra-challenge-crm.example.com.conf'");
    $this->ssh->assertRanScriptContaining('server_name crm.upentra.internal crm.example.com;');
    Bus::assertDispatched(IssueCertificate::class, fn (IssueCertificate $job) => $job->domainId === $domain->id);
});

it('verifies a Cloudflare-proxied domain by TXT record when the HTTP challenge is blocked', function () {
    Bus::fake([IssueCertificate::class]);
    $app = cfApp();
    $domain = cfDomain($app, ['verification_token' => str_repeat('b', 32)]);
    $this->resolver->set('crm.example.com', CF_PROXY_IPS)
        ->setRecords('_upentra-challenge.crm.example.com', ['TXT' => ['upentra-verify='.str_repeat('b', 32)]]);
    Http::fake(['*' => Http::response('blocked', 403)]);

    app(VerifyDomain::class)->handle($domain);

    expect($domain->fresh()->verified_at)->not->toBeNull()
        ->and($domain->fresh()->behind_cloudflare)->toBeTrue();
});

it('explains how to verify a Cloudflare-proxied domain when neither check passes', function () {
    $app = cfApp();
    $ip = Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4');
    $domain = cfDomain($app);
    $this->resolver->set('crm.example.com', CF_PROXY_IPS);
    Http::fake(['*' => Http::response('blocked', 403)]);

    $response = $this->actingAs(cfOwner($app))->post("/apps/{$app->ulid}/domains/{$domain->ulid}/verify");

    $domain->refresh();
    $token = $domain->verification_token;
    expect($token)->not->toBeNull()
        ->and($domain->verified_at)->toBeNull()
        ->and($domain->behind_cloudflare)->toBeTrue()
        ->and($domain->failure_reason)->toContain('proxied through Cloudflare')
        ->and($domain->failure_reason)->toContain($ip)
        ->and($domain->failure_reason)->toContain("TXT record _upentra-challenge.crm.example.com with the value upentra-verify={$token}")
        ->and($domain->failure_reason)->not->toContain('points to 172.67.134.245');
    $response->assertSessionHasErrors('hostname');
    // The temporary challenge server is removed even when the check fails.
    $this->ssh->assertRanScriptContaining("rm -f '/etc/nginx/sites-enabled/upentra-challenge-crm.example.com.conf'");
});

it('keeps the token across attempts so a TXT record added later still matches', function () {
    $app = cfApp();
    $domain = cfDomain($app);
    $this->resolver->set('crm.example.com', CF_PROXY_IPS);
    Http::fake(['*' => Http::response('blocked', 403)]);

    try {
        app(VerifyDomain::class)->handle($domain);
    } catch (Throwable) {
    }
    $first = $domain->fresh()->verification_token;
    try {
        app(VerifyDomain::class)->handle($domain->fresh());
    } catch (Throwable) {
    }

    expect($domain->fresh()->verification_token)->toBe($first);
});

it('still explains a wrong A record for domains outside Cloudflare', function () {
    $app = cfApp();
    $ip = Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4');
    $domain = cfDomain($app);
    $this->resolver->set('crm.example.com', ['198.51.100.1']);
    Http::fake();

    $this->actingAs(cfOwner($app))->post("/apps/{$app->ulid}/domains/{$domain->ulid}/verify")
        ->assertSessionHasErrors(['hostname' => "crm.example.com points to 198.51.100.1. Add an A record for crm.example.com pointing to {$ip}, then verify again."]);
    Http::assertNothingSent();
    expect($domain->fresh()->behind_cloudflare)->toBeFalse();
});

it('marks a domain that moved to a direct A record as no longer behind Cloudflare', function () {
    Bus::fake([IssueCertificate::class]);
    $app = cfApp();
    $domain = cfDomain($app, ['behind_cloudflare' => true]);
    $this->resolver->set('crm.example.com', [Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4')]);

    app(VerifyDomain::class)->handle($domain);

    expect($domain->fresh()->behind_cloudflare)->toBeFalse();
});

it('explains a failed certificate for a Cloudflare-proxied domain', function () {
    FakeSshService::install()->respondTo('/certbot certonly/', new CommandResult(1, "Challenge failed for domain crm.example.com\nInvalid response from http://crm.example.com/.well-known/acme-challenge/x: 403\n", false));
    $domain = cfDomain(cfApp(), ['verified_at' => now(), 'behind_cloudflare' => true]);

    (new IssueCertificate($domain->id))->handle(app(SiteRefresher::class), app(SshService::class), app(ScriptRenderer::class));

    $reason = $domain->fresh()->failure_reason;
    expect($domain->fresh()->certificate_status)->toBe('failed')
        ->and($reason)->toContain('through Cloudflare')
        ->and($reason)->toContain('/.well-known/acme-challenge/')
        ->and($reason)->toContain('DNS only');
});

it('makes nginx trust Cloudflare for visitors\' real IPs', function () {
    $config = CloudflareNetwork::nginxRealIpConfig();

    expect($config)->toContain("set_real_ip_from 173.245.48.0/20;\n")
        ->toContain("set_real_ip_from 172.64.0.0/13;\n")
        ->toContain("set_real_ip_from 2606:4700::/32;\n")
        ->toContain("real_ip_header CF-Connecting-IP;\n");

    $script = app(ScriptRenderer::class)->render('deploy.install-site', ['slug' => 'crm', 'config' => "server {}\n", 'upstreamPort' => null]);
    expect($script)->toContain('/etc/nginx/conf.d/upentra-cloudflare-realip.conf')
        ->toContain(base64_encode($config));
});

it('tells the app page a domain is behind Cloudflare', function () {
    $app = cfApp();
    cfDomain($app, ['behind_cloudflare' => true, 'verification_token' => str_repeat('c', 32)]);

    $domains = app(ApplicationPresenter::class)->domains($app);
    $custom = collect($domains)->firstWhere('hostname', 'crm.example.com');

    expect($custom['behindCloudflare'])->toBeTrue()
        ->and($custom['txtRecord'])->toBe(['name' => '_upentra-challenge.crm.example.com', 'value' => 'upentra-verify='.str_repeat('c', 32)]);
});

it('allows one custom domain per app until it is removed', function () {
    $app = cfApp();
    $owner = cfOwner($app);
    $this->actingAs($owner)->post("/apps/{$app->ulid}/domains", ['hostname' => 'crm.example.com'])->assertSessionHasNoErrors();

    $this->actingAs($owner)->post("/apps/{$app->ulid}/domains", ['hostname' => 'www.example.com'])
        ->assertSessionHasErrors(['hostname' => 'This app already has a custom domain. Remove it to connect a different one.']);
    expect(Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'custom')->count())->toBe(1);

    $domain = Domain::withoutTeamScope()->where('hostname', 'crm.example.com')->sole();
    $this->actingAs($owner)->delete("/apps/{$app->ulid}/domains/{$domain->ulid}")->assertRedirect();

    $this->actingAs($owner)->post("/apps/{$app->ulid}/domains", ['hostname' => 'www.example.com'])->assertSessionHasNoErrors();
});

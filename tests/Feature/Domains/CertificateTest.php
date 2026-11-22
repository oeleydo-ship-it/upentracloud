<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Actions\VerifyDomain;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\FakeDnsResolver;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['domains.acme_email' => 'ssl@upentra.test']);
    FakeDns::install();
});

function certApp(): Application
{
    $app = Application::factory()->type(AppType::Laravel)->create(['slug' => 'shop']);
    Deployment::factory()->create(['application_id' => $app->id])->forceFill(['status' => DeploymentStatus::Completed])->save();

    return $app;
}

function certDomain(Application $app, string $hostname = 'shop.example.com', array $attributes = []): Domain
{
    return Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id,
        'hostname' => $hostname, 'kind' => 'custom', 'verified_at' => now(), ...$attributes]);
}

it('issues a certificate with the webroot and serves the domain over https', function () {
    $ssh = FakeSshService::install()->respondTo('/certbot certonly/', new CommandResult(0, "Successfully received certificate.\n::expires:: notAfter=Feb 20 12:00:00 2027 GMT\n", false));
    $domain = certDomain(certApp());

    (new IssueCertificate($domain->id))->handle(app(SiteRefresher::class), app(SshService::class), app(ScriptRenderer::class));

    $domain->refresh();
    expect($domain->certificate_status)->toBe('issued')
        ->and($domain->certificate_expires_at->toDateString())->toBe('2027-02-20')
        ->and($domain->failure_reason)->toBeNull();
    $ssh->assertRanScriptContaining("certbot certonly --webroot -w /var/www/letsencrypt -d 'shop.example.com' --cert-name 'shop.example.com' --non-interactive --agree-tos -m 'ssl@upentra.test' --keep-until-expiring --deploy-hook 'systemctl reload nginx'");
    $ssh->assertRanScriptContaining('ssl_certificate /etc/letsencrypt/live/shop.example.com/fullchain.pem;');
});

it('explains a failed certificate in plain words', function (string $output, string $reason) {
    FakeSshService::install()->respondTo('/certbot certonly/', new CommandResult(1, $output, false));
    $app = certApp();
    $domain = certDomain($app);
    $ip = Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4');

    (new IssueCertificate($domain->id))->handle(app(SiteRefresher::class), app(SshService::class), app(ScriptRenderer::class));

    expect($domain->fresh()->certificate_status)->toBe('failed')
        ->and($domain->fresh()->failure_reason)->toBe(str_replace('{ip}', $ip, $reason));
})->with([
    'unreachable' => ["Challenge failed for domain shop.example.com\nTimeout during connect (likely firewall problem)\n",
        "Let's Encrypt couldn't reach shop.example.com. Check the A record points to {ip} and port 80 is open."],
    'rate limited' => ["too many certificates (5) already issued for this exact set of domains\n",
        "Let's Encrypt's limit for shop.example.com was reached. Upentra will try again later."],
]);

it('keeps hostile hostnames out of the shell', function () {
    $script = app(ScriptRenderer::class)->render('domains.issue-certificate', ['hostname' => "a.com'; id #", 'email' => 'x@y.z']);

    expect($script)->toContain("-d 'a.com'\\''; id #'");
});

it('requests certificates for verified domains after a successful deploy', function () {
    Bus::fake([IssueCertificate::class]);
    FakeDnsResolver::install();
    FakeSshService::install()
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
    $app = Application::factory()->type(AppType::Laravel)->create();
    $platform = app(CreatePlatformDomain::class)->handle($app);
    $issued = certDomain($app, 'old.example.com', ['certificate_status' => 'issued']);
    certDomain($app, 'pending.example.com', ['verified_at' => null]);

    app(QueueDeployment::class)->handle($app, 'manual');

    Bus::assertDispatched(IssueCertificate::class, fn (IssueCertificate $job) => $job->domainId === $platform->id);
    Bus::assertDispatchedTimes(IssueCertificate::class, 1);
});

it('requests a certificate when a domain of a deployed app is verified', function () {
    Bus::fake([IssueCertificate::class]);
    FakeSshService::install();
    $app = certApp();
    $domain = certDomain($app, 'new.example.com', ['verified_at' => null]);
    FakeDnsResolver::install()->set('new.example.com', [Server::withoutTeamScope()->whereKey($app->server_id)->value('ipv4')]);

    app(VerifyDomain::class)->handle($domain);

    Bus::assertDispatched(IssueCertificate::class, fn (IssueCertificate $job) => $job->domainId === $domain->id);
});

it('records expiry dates from the daily certificate check', function () {
    $app = certApp();
    $domain = certDomain($app, 'shop.example.com', ['certificate_status' => 'issued', 'certificate_expires_at' => now()->addDays(5)]);
    FakeSshService::install()->respondTo('/certbot certificates/', new CommandResult(0, <<<'TXT'
        Found the following certs:
          Certificate Name: shop.example.com
            Domains: shop.example.com
            Expiry Date: 2027-03-01 08:00:00+00:00 (VALID: 89 days)
            Certificate Path: /etc/letsencrypt/live/shop.example.com/fullchain.pem
        TXT, false));

    $this->artisan('certificates:check')->assertSuccessful();

    expect($domain->fresh()->certificate_expires_at->toDateString())->toBe('2027-03-01');
});

it('renders an https server per certificate and redirects those hosts', function () {
    $conf = NginxSite::render(['slug' => 'shop', 'mode' => 'php', 'serverNames' => ['shop.upentra.internal', 'shop.example.com', 'www.example.com'],
        'webDirectory' => 'public', 'certificates' => ['shop.example.com']]);

    expect($conf)->toContain("server_name shop.upentra.internal www.example.com;\n")
        ->toContain('return 301 https://$host$request_uri;')
        ->toContain("listen 443 ssl http2;\n    listen [::]:443 ssl http2;\n    server_name shop.example.com;")
        // Ubuntu 24.04 ships nginx 1.24, which doesn't know the 1.25+ `http2 on;` directive.
        ->not->toContain('http2 on;')
        ->toContain('ssl_certificate_key /etc/letsencrypt/live/shop.example.com/privkey.pem;')
        ->and(substr_count($conf, 'location ^~ /.well-known/acme-challenge/'))->toBe(3);
});

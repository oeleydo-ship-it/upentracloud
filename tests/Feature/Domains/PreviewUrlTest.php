<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\FakeDnsResolver;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Monitoring\Jobs\CheckDomainUptime;
use App\Domains\Monitoring\Jobs\CheckUptime;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    config(['domains.platform_domain' => 'upentra.test']);
    FakeDns::install();
    FakeDnsResolver::install();
    $this->ssh = FakeSshService::install();
});

function previewOwner(Application $app): User
{
    $owner = User::query()->whereKey(Team::query()->whereKey($app->team_id)->value('owner_id'))->sole();
    $owner->forceFill(['current_team_id' => $app->team_id])->save();

    return $owner;
}

/** A deployed static app with its free address and, optionally, a custom domain. */
function previewApp(?array $custom = ['verified_at' => 'now', 'certificate_status' => 'issued'], array $attributes = []): Application
{
    $app = Application::factory()->create(['slug' => 'shop', 'type' => AppType::Static, ...$attributes]);
    Deployment::factory()->create(['application_id' => $app->id])->forceFill(['status' => DeploymentStatus::Completed])->save();
    app(CreatePlatformDomain::class)->handle($app);
    Domain::withoutTeamScope()->where('application_id', $app->id)->update(['certificate_status' => 'issued']);

    if ($custom !== null) {
        Domain::query()->forceCreate([
            'ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id,
            'hostname' => 'example.com', 'kind' => 'custom',
            'verified_at' => ($custom['verified_at'] ?? null) === 'now' ? now() : null,
            'certificate_status' => $custom['certificate_status'] ?? 'none',
        ]);
    }

    return $app->fresh();
}

function freeHost(Application $app): string
{
    return (string) Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'platform')->value('hostname');
}

it('disables the free address once a verified HTTPS custom domain exists, and nginx stops serving it', function () {
    $app = previewApp();
    $free = freeHost($app);

    $this->actingAs(previewOwner($app))->post("/apps/{$app->ulid}/preview-url", ['disabled' => true])->assertRedirect()->assertSessionHasNoErrors();

    expect($app->fresh()->preview_url_disabled)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'app.preview_url_disabled')->exists())->toBeTrue();

    $script = collect($this->ssh->scripts)->last()['script'];
    // The app itself only answers to the internal and custom hostnames.
    expect($script)->toContain("server_name shop.upentra.internal;\n")
        ->and($script)->toContain("server_name example.com;\n")
        ->and($script)->not->toContain("{$free} example.com")
        // The free hostname gets its own block that refuses everything except certificate renewal.
        ->and($script)->toContain("server_name {$free};");
});

it('renders the free hostname as a 404-only server on HTTP and HTTPS, keeping certificate renewal', function () {
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();
    $free = freeHost($app);

    $config = app(SiteConfig::class)->render($app, AppType::Static);

    expect($config)->not->toMatch('/server_name [^;]*'.preg_quote($free, '/').'[^;]*example\.com/')
        ->and($config)->toContain("server_name {$free};\n")
        ->and($config)->toContain("ssl_certificate /etc/letsencrypt/live/{$free}/fullchain.pem;");

    // Every block naming the free host answers 404 and never reaches the app's root.
    preg_match_all('/server \{[^{}]*server_name '.preg_quote($free, '/').';(?:[^{}]|\{[^{}]*\})*\}/', $config, $blocks);
    expect($blocks[0])->toHaveCount(2);
    foreach ($blocks[0] as $block) {
        expect($block)->toContain('return 404;')
            ->and($block)->not->toContain('root /home/upentra/apps/')
            ->and($block)->toContain('location ^~ /.well-known/acme-challenge/');
    }
});

it('keeps the free address off across redeploys', function () {
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();

    $data = app(SiteConfig::class)->installData($app, AppType::Static, null, null);

    expect($data['config'])->toContain("server_name example.com;\n")
        ->and($data['config'])->not->toContain(freeHost($app).' example.com')
        ->and($data['config'])->toContain('preview URL disabled');
});

it('serves the free address again if the custom domain loses HTTPS, so the app stays reachable', function () {
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();
    Domain::withoutTeamScope()->where('hostname', 'example.com')->update(['certificate_status' => 'failed']);

    $config = app(SiteConfig::class)->render($app->fresh(), AppType::Static);

    expect($config)->toContain('server_name shop.upentra.internal example.com;')
        ->and($config)->toContain('server_name '.freeHost($app).";\n    ssl_certificate")
        ->and($config)->not->toContain('preview URL disabled');
});

it('refuses to disable the free address without a verified custom domain with HTTPS', function (?array $custom) {
    $app = previewApp($custom);

    $this->actingAs(previewOwner($app))->post("/apps/{$app->ulid}/preview-url", ['disabled' => true])
        ->assertSessionHasErrors('preview_url');

    expect($app->fresh()->preview_url_disabled)->toBeFalse();
})->with([
    'no custom domain' => [null],
    'unverified' => [['verified_at' => null, 'certificate_status' => 'none']],
    'verified without HTTPS' => [['verified_at' => 'now', 'certificate_status' => 'none']],
    'certificate failed' => [['verified_at' => 'now', 'certificate_status' => 'failed']],
]);

it('restores the free address and requests its certificate when it has none', function () {
    Queue::fake([IssueCertificate::class]);
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();
    $free = Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'platform')->sole();
    $free->forceFill(['certificate_status' => 'none'])->save();

    $this->actingAs(previewOwner($app))->post("/apps/{$app->ulid}/preview-url", ['disabled' => false])->assertRedirect()->assertSessionHasNoErrors();

    expect($app->fresh()->preview_url_disabled)->toBeFalse();
    $this->ssh->assertRanScriptContaining("server_name shop.upentra.internal {$free->hostname};");
    Queue::assertPushed(IssueCertificate::class, fn (IssueCertificate $job) => $job->domainId === $free->id);
});

it('blocks removing the custom domain while the free address is disabled', function () {
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();
    $custom = Domain::withoutTeamScope()->where('hostname', 'example.com')->sole();

    $this->actingAs(previewOwner($app))->delete("/apps/{$app->ulid}/domains/{$custom->ulid}")
        ->assertSessionHasErrors('hostname');

    expect($custom->fresh())->not->toBeNull()
        ->and($app->fresh()->preview_url_disabled)->toBeTrue();
});

it('stops uptime checks of the disabled free address', function () {
    Queue::fake([CheckDomainUptime::class]);
    $app = previewApp(attributes: ['server_id' => Server::factory()->ready()->create()->id]);
    $app->forceFill(['preview_url_disabled' => true])->save();
    $free = Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'platform')->sole();
    $custom = Domain::withoutTeamScope()->where('hostname', 'example.com')->sole();

    (new CheckUptime)->handle();

    Queue::assertPushed(CheckDomainUptime::class, fn ($job) => $job->domainId === $custom->id);
    Queue::assertNotPushed(CheckDomainUptime::class, fn ($job) => $job->domainId === $free->id);
});

it('links the app to its custom domain and reports the toggle state on the app page', function () {
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();

    $this->actingAs(previewOwner($app))->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('app.url', 'https://example.com')
            ->where('app.previewUrl.disabled', true)
            ->where('app.previewUrl.canDisable', true)
            ->where('app.previewUrl.reason', null));
});

it('explains why the toggle is unavailable', function () {
    $app = previewApp(['verified_at' => 'now', 'certificate_status' => 'none']);

    $this->actingAs(previewOwner($app))->get("/apps/{$app->ulid}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('app.previewUrl.disabled', false)
            ->where('app.previewUrl.canDisable', false)
            ->where('app.previewUrl.reason', fn ($reason) => is_string($reason) && str_contains($reason, 'HTTPS')));
});

it('gives marketplace apps their custom domain as UPENTRA_DOMAIN while the free address is off', function () {
    $app = previewApp();
    $app->forceFill(['preview_url_disabled' => true])->save();

    $reserved = app(ComposeRenderer::class)->reserved($app);

    expect($reserved['UPENTRA_DOMAIN'])->toBe('example.com')
        ->and($reserved['UPENTRA_URL'])->toBe('https://example.com');
});

it('leaves staging sites on their own free address', function () {
    $live = previewApp();
    $live->forceFill(['preview_url_disabled' => true])->save();
    $stage = Application::factory()->create(['slug' => 'shop-staging', 'type' => AppType::Static, 'team_id' => $live->team_id, 'server_id' => $live->server_id]);
    $stage->forceFill(['staging_for_id' => $live->id])->save();
    app(CreatePlatformDomain::class)->handle($stage);

    $config = app(SiteConfig::class)->render($stage->fresh(), AppType::Static);

    expect($config)->toContain('server_name shop-staging.upentra.internal '.freeHost($stage).';');
});

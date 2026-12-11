<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/** @return array{user: User, app: Application} */
function horizonApp(bool $live = false): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_id' => $user->id]);
    $user->forceFill(['current_team_id' => $team->id])->save();
    $server = Server::factory()->for($team)->create(['status' => ServerStatus::Ready]);
    $app = Application::factory()->for($team)->for($server)->create(['type' => AppType::Laravel, 'slug' => 'shop']);

    if ($live) {
        Deployment::factory()->for($app)->create(['team_id' => $team->id, 'status' => DeploymentStatus::Completed]);
    }

    return ['user' => $user, 'app' => $app];
}

it('gives Horizon a username and an encrypted password when it is enabled', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/service", ['service' => 'horizon', 'enabled' => true])
        ->assertRedirect();

    $app->refresh();
    expect($app->horizon_user)->toBe('horizon')
        ->and($app->horizon_password)->toBeString()->toHaveLength(24);

    $raw = DB::table('applications')->where('id', $app->id)->value('horizon_password');
    expect($raw)->not->toBe($app->horizon_password)
        ->and(decrypt($raw, false))->toBe($app->horizon_password);
});

it('keeps the same credentials when Horizon is turned off and on again', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();
    $setup = app(LaravelAppSetup::class);

    $setup->toggleService($app, 'horizon', true);
    $password = $app->fresh()->horizon_password;
    $setup->toggleService($app->fresh(), 'horizon', false);
    $setup->toggleService($app->fresh(), 'horizon', true);

    expect($app->fresh()->horizon_password)->toBe($password);
});

it('protects /horizon in the nginx site only while Horizon is on with credentials', function (): void {
    ['app' => $app] = horizonApp();
    $site = app(SiteConfig::class);

    expect($site->render($app, AppType::Laravel))->not->toContain('horizon');

    app(LaravelAppSetup::class)->toggleService($app, 'horizon', true);
    $app->refresh();
    $config = $site->render($app, AppType::Laravel);

    expect($config)
        ->toContain('location ~* ^/(index\.php/+)?horizon(/|$) {')
        ->toContain('auth_basic_user_file /etc/nginx/upentra/shop.horizon.htpasswd;')
        ->toContain('fastcgi_param UPENTRA_HORIZON_USER $remote_user;')
        ->toContain('fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;')
        // The app's nonce-only CSP would block Horizon's inline script and leave the page blank.
        ->toContain('fastcgi_hide_header Content-Security-Policy;')
        ->toContain("add_header Content-Security-Policy \"default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval';");
    // The Horizon location must win over the generic PHP one.
    expect(strpos($config, 'horizon(/|$)'))->toBeLessThan(strpos($config, 'location ~ \.php$'));

    $data = $site->installData($app, AppType::Laravel, null, null);
    [$user, $hash] = explode(':', trim(base64_decode((string) $data['dashboardHtpasswd']['horizon'])), 2);
    expect($user)->toBe('horizon')
        ->and(password_verify($app->horizon_password, $hash))->toBeTrue();

    $script = app(ScriptRenderer::class)->render('deploy.install-site', $data);
    expect($script)->toContain('base64 -d > "$dashboard_tmp"')->toContain("'/etc/nginx/upentra/shop.horizon.htpasswd'")->toContain("rm -f '/etc/nginx/upentra/shop.pulse.htpasswd'");
});

it('removes the Horizon htpasswd file when Horizon is off', function (): void {
    ['app' => $app] = horizonApp();

    $data = app(SiteConfig::class)->installData($app, AppType::Laravel, null, null);
    expect($data['dashboardHtpasswd'])->toBe(['horizon' => null, 'pulse' => null]);

    $script = app(ScriptRenderer::class)->render('deploy.install-site', $data);
    expect($script)->toContain("rm -f '/etc/nginx/upentra/shop.horizon.htpasswd'");
});

it('leaves the nginx site unchanged when the horizon option is not set', function (): void {
    $site = ['slug' => 'shop', 'mode' => 'php', 'serverNames' => ['shop.example.com']];

    expect(NginxSite::render($site))->not->toContain('horizon')
        ->and(NginxSite::render([...$site, 'dashboards' => ['horizon']]))->toContain('shop.horizon.htpasswd');
});

it('installs the Horizon gate on deploy only when the release has no provider of its own', function (): void {
    ['app' => $app] = horizonApp();
    $setup = app(LaravelAppSetup::class);
    $setup->toggleService($app, 'horizon', true);

    $script = app(ScriptRenderer::class)->render('deploy.install-laravel', [
        'appPath' => $app->path(),
        'release' => $app->path().'/releases/1',
        'laravelPackages' => $setup->packagesForDeploy($app->fresh()),
        'dashboardInstall' => $setup->dashboardInstallScript($app->fresh()),
    ]);

    expect($script)
        ->toContain("composer require 'laravel/horizon' --no-interaction")
        ->toContain('horizon_provider=app/Providers/HorizonServiceProvider.php')
        // Horizon's stub from an earlier live install is not in git, so it gets replaced; a committed provider does not.
        ->toContain('! git -c safe.directory="$PWD" ls-files --error-unmatch "$horizon_provider"')
        ->toContain('addProviderToBootstrapFile')
        ->toContain('"${PHP_BIN:-php}" artisan horizon:install --no-interaction')
        ->toContain('| base64 -d > "$horizon_provider"');

    preg_match("/printf '%s' '([A-Za-z0-9+\\/=]+)' \\| base64 -d /", $script, $match);
    expect(base64_decode($match[1] ?? ''))
        ->toStartWith("<?php\n\nnamespace App\\Providers;")
        ->not->toContain("\r")
        ->toContain('class HorizonServiceProvider extends HorizonApplicationServiceProvider')
        ->toContain("request()->server('UPENTRA_HORIZON_USER', '')");
});

it('reveals the Horizon password to people who can update the app, and records it', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();
    app(LaravelAppSetup::class)->toggleService($app, 'horizon', true);
    $app->refresh();

    $this->actingAs($user)
        ->getJson("/apps/{$app->ulid}/laravel/horizon/credentials")
        ->assertOk()
        ->assertJson(['username' => 'horizon', 'password' => $app->horizon_password]);

    expect(AuditLog::query()->where('action', 'app.horizon_password_revealed')->exists())->toBeTrue();

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)
        ->getJson("/apps/{$app->ulid}/laravel/horizon/credentials")
        ->assertStatus(404);
});

it('does not reveal anything while Horizon is off', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();

    $this->actingAs($user)
        ->getJson("/apps/{$app->ulid}/laravel/horizon/credentials")
        ->assertNotFound();
});

it('shows the Horizon link and username on the app page but not the password', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();
    app(LaravelAppSetup::class)->toggleService($app, 'horizon', true);
    $password = $app->fresh()->horizon_password;

    $response = $this->actingAs($user)->get("/apps/{$app->ulid}");
    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.laravelDashboards.horizon.username', 'horizon')
        ->where('app.laravelDashboards.horizon.hasPassword', true)
        ->where('app.laravelDashboards.pulse', null));

    expect($response->getContent())->not->toContain($password);
});

it('regenerates the password and reinstalls the nginx site on a live app', function (): void {
    $ssh = FakeSshService::install();
    ['user' => $user, 'app' => $app] = horizonApp(live: true);
    $app->forceFill(['laravel_services' => ['horizon' => true], 'horizon_user' => 'horizon', 'horizon_password' => 'old-password'])->save();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/horizon/password")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $app->refresh();
    expect($app->horizon_password)->not->toBe('old-password')->toHaveLength(24);
    $ssh->assertRanScriptContaining('shop.horizon.htpasswd');
    // The live release gets the Upentra gate too, so no redeploy is needed.
    $ssh->assertRanScriptContaining('Upentra Horizon gate installed.');
    expect(AuditLog::query()->where('action', 'app.horizon_password_regenerated')->exists())->toBeTrue();
});

it('creates a password for an app that enabled Horizon before credentials existed', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();
    $app->forceFill(['laravel_services' => ['horizon' => true]])->save();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/horizon/password")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($app->fresh()->horizon_user)->toBe('horizon')
        ->and($app->fresh()->horizon_password)->toHaveLength(24);
});

it('refuses to set a Horizon password while Horizon is off', function (): void {
    ['user' => $user, 'app' => $app] = horizonApp();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/horizon/password")
        ->assertSessionHasErrors('runtime');
});

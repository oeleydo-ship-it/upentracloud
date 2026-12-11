<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\AppDashboards;
use App\Domains\Applications\Services\LaravelAppSetup;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

/** @return array{user: User, app: Application} */
function pulseApp(bool $live = false): array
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

it('gives Pulse a username and an encrypted password when the plugin is installed', function (): void {
    ['user' => $user, 'app' => $app] = pulseApp();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/plugin", ['package' => 'laravel/pulse'])
        ->assertRedirect();

    $app->refresh();
    expect($app->pulse_user)->toBe('pulse')
        ->and($app->pulse_password)->toBeString()->toHaveLength(24);

    $raw = DB::table('applications')->where('id', $app->id)->value('pulse_password');
    expect($raw)->not->toBe($app->pulse_password)
        ->and(decrypt($raw, false))->toBe($app->pulse_password);
});

it('does not create Pulse credentials for other plugins', function (): void {
    ['app' => $app] = pulseApp();

    app(LaravelAppSetup::class)->installPlugin($app, 'laravel/telescope');

    expect($app->fresh()->pulse_password)->toBeNull();
});

it('protects /pulse in the nginx site once Pulse is installed', function (): void {
    ['app' => $app] = pulseApp();
    $site = app(SiteConfig::class);

    expect($site->render($app, AppType::Laravel))->not->toContain('pulse');

    app(LaravelAppSetup::class)->installPlugin($app, 'laravel/pulse');
    $app->refresh();
    $config = $site->render($app, AppType::Laravel);

    expect($config)
        ->toContain('location ~* ^/(index\.php/+)?pulse(/|$) {')
        ->toContain('auth_basic "Pulse";')
        ->toContain('auth_basic_user_file /etc/nginx/upentra/shop.pulse.htpasswd;')
        ->toContain('fastcgi_param UPENTRA_PULSE_USER $remote_user;')
        ->not->toContain('horizon');
    expect(strpos($config, 'pulse(/|$)'))->toBeLessThan(strpos($config, 'location ~ \.php$'));

    $data = $site->installData($app, AppType::Laravel, null, null);
    [$user, $hash] = explode(':', trim(base64_decode((string) $data['dashboardHtpasswd']['pulse'])), 2);
    expect($user)->toBe('pulse')
        ->and(password_verify((string) $app->pulse_password, $hash))->toBeTrue()
        ->and($data['dashboardHtpasswd']['horizon'])->toBeNull();

    $script = app(ScriptRenderer::class)->render('deploy.install-site', $data);
    expect($script)
        ->toContain("'/etc/nginx/upentra/shop.pulse.htpasswd'")
        ->toContain("rm -f '/etc/nginx/upentra/shop.horizon.htpasswd'");
});

it('guards Horizon and Pulse side by side with separate logins', function (): void {
    ['app' => $app] = pulseApp();
    $setup = app(LaravelAppSetup::class);
    $setup->toggleService($app, 'horizon', true);
    $setup->installPlugin($app->fresh(), 'laravel/pulse');
    $app->refresh();

    expect(AppDashboards::protectedNames($app))->toBe(['horizon', 'pulse'])
        ->and($app->horizon_password)->not->toBe($app->pulse_password);

    $config = app(SiteConfig::class)->render($app, AppType::Laravel);
    expect($config)->toContain('shop.horizon.htpasswd')->toContain('shop.pulse.htpasswd');
});

it('installs the Upentra Pulse gate on deploy as its own provider', function (): void {
    ['app' => $app] = pulseApp();
    $setup = app(LaravelAppSetup::class);
    $setup->installPlugin($app, 'laravel/pulse');

    $script = app(ScriptRenderer::class)->render('deploy.install-laravel', [
        'appPath' => $app->path(),
        'release' => $app->path().'/releases/1',
        'laravelPackages' => $setup->packagesForDeploy($app->fresh()),
        'dashboardInstall' => $setup->dashboardInstallScript($app->fresh()),
    ]);

    expect($script)
        ->toContain('"$COMPOSER_BIN" require '."'laravel/pulse' --no-interaction")
        ->toContain('| base64 -d > app/Providers/UpentraPulseServiceProvider.php')
        ->toContain('grep -qF UpentraPulseServiceProvider bootstrap/providers.php')
        // Pulse's tables come from the package's own fixed-name migration, never a republished copy.
        ->toContain('"${PHP_BIN:-php}" artisan migrate --force --no-interaction --path=vendor/laravel/pulse/database/migrations')
        ->not->toContain('vendor:publish')
        ->not->toContain('HorizonServiceProvider');

    preg_match("/printf '%s' '([A-Za-z0-9+\\/=]+)' \\| base64 -d > app\\/Providers\\/UpentraPulseServiceProvider/", $script, $match);
    $provider = base64_decode($match[1] ?? '');
    expect($provider)
        ->toStartWith("<?php\n\nnamespace App\\Providers;")
        ->not->toContain("\r")
        ->toContain('class UpentraPulseServiceProvider extends ServiceProvider')
        ->toContain("Gate::define('viewPulse'")
        ->toContain("server('UPENTRA_PULSE_USER', '')")
        // Livewire refreshes the dashboard through its own route, so the signed-in session is remembered.
        ->toContain("session()->put('upentra_pulse_user'");
});

it('admits only requests nginx signed in, and their session for Livewire refreshes', function (): void {
    preg_match("/printf '%s' '([A-Za-z0-9+\\/=]+)'/", AppDashboards::installScript('pulse'), $match);
    $code = base64_decode($match[1]);
    $class = 'UpentraPulseProbe'.bin2hex(random_bytes(4));
    eval(str_replace(['<?php', 'namespace App\\Providers;', 'class UpentraPulseServiceProvider'], ['', '', "class {$class}"], $code));
    (new $class(app()))->boot();

    $gate = fn () => Gate::check('viewPulse', [null]);
    $session = app('session')->driver('array');

    // A plain request (no nginx login): denied.
    $request = Request::create('/pulse');
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    expect($gate())->toBeFalse();

    // nginx passed the login on /pulse: admitted, and the session remembers it.
    $request = Request::create('/pulse', server: ['UPENTRA_PULSE_USER' => 'pulse']);
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    expect($gate())->toBeTrue();

    // Livewire's update route in the same session: admitted.
    $request = Request::create('/livewire/update', 'POST');
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    expect($gate())->toBeTrue();

    // Another session on the Livewire route: denied.
    $request = Request::create('/livewire/update', 'POST');
    $other = new Store('other', new ArraySessionHandler(10));
    $request->setLaravelSession($other);
    app()->instance('request', $request);
    expect($gate())->toBeFalse();
});

it('shows the Pulse link and username on the app page but not the password', function (): void {
    ['user' => $user, 'app' => $app] = pulseApp();
    app(LaravelAppSetup::class)->installPlugin($app, 'laravel/pulse');
    $password = (string) $app->fresh()->pulse_password;

    $response = $this->actingAs($user)->get("/apps/{$app->ulid}");
    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.laravelDashboards.pulse.username', 'pulse')
        ->where('app.laravelDashboards.pulse.hasPassword', true)
        ->where('app.laravelDashboards.horizon', null));

    expect($response->getContent())->not->toContain($password);
});

it('reveals the Pulse password to people who can update the app, and records it', function (): void {
    ['user' => $user, 'app' => $app] = pulseApp();
    app(LaravelAppSetup::class)->installPlugin($app, 'laravel/pulse');
    $app->refresh();

    $this->actingAs($user)
        ->getJson("/apps/{$app->ulid}/laravel/pulse/credentials")
        ->assertOk()
        ->assertJson(['username' => 'pulse', 'password' => $app->pulse_password]);

    expect(AuditLog::query()->where('action', 'app.pulse_password_revealed')->exists())->toBeTrue();

    $stranger = User::factory()->withPersonalTeam()->create();
    $this->actingAs($stranger)
        ->getJson("/apps/{$app->ulid}/laravel/pulse/credentials")
        ->assertNotFound();
});

it('does not reveal or set a Pulse password while Pulse is not installed', function (): void {
    ['user' => $user, 'app' => $app] = pulseApp();

    $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/pulse/credentials")->assertNotFound();
    $this->actingAs($user)->post("/apps/{$app->ulid}/laravel/pulse/password")->assertSessionHasErrors('runtime');
    $this->actingAs($user)->getJson("/apps/{$app->ulid}/laravel/telescope/credentials")->assertNotFound();
});

it('regenerates the Pulse password, installs the gate and reinstalls nginx on a live app', function (): void {
    $ssh = FakeSshService::install();
    ['user' => $user, 'app' => $app] = pulseApp(live: true);
    $app->forceFill(['laravel_plugins' => ['laravel/pulse'], 'pulse_user' => 'pulse', 'pulse_password' => 'old-password'])->save();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/pulse/password")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $app->refresh();
    expect($app->pulse_password)->not->toBe('old-password')->toHaveLength(24);
    $ssh->assertRanScriptContaining('Upentra Pulse gate installed.');
    $ssh->assertRanScriptContaining('shop.pulse.htpasswd');
    expect(AuditLog::query()->where('action', 'app.pulse_password_regenerated')->exists())->toBeTrue();
});

it('creates a password for an app that installed Pulse before credentials existed', function (): void {
    ['user' => $user, 'app' => $app] = pulseApp();
    $app->forceFill(['laravel_plugins' => ['laravel/pulse']])->save();

    $this->actingAs($user)
        ->post("/apps/{$app->ulid}/laravel/pulse/password")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($app->fresh()->pulse_user)->toBe('pulse')
        ->and($app->fresh()->pulse_password)->toHaveLength(24);
});

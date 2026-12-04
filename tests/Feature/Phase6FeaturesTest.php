<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSnapshot;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => confirmedIdentity()); // these tests are about other things than the step-up check

test('server snapshots can be created via DigitalOcean API and deleted', function () {
    Http::fake([
        'api.digitalocean.com/v2/droplets/998877/actions' => Http::response([
            'action' => ['id' => 1, 'status' => 'in-progress', 'type' => 'snapshot'],
        ], 201),
    ]);

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $account = ProviderAccount::query()->create([
        'team_id' => $team->id,
        'type' => ProviderType::DigitalOcean,
        'name' => 'DO Prod',
        'credentials' => ['token' => 'dop_v1_test'],
    ]);

    $server = Server::factory()->create([
        'team_id' => $team->id,
        'provider_account_id' => $account->id,
        'provider_type' => ProviderType::DigitalOcean,
        'provider_server_id' => '998877',
        'mode' => ServerMode::OwnProvider,
        'status' => ServerStatus::Ready,
    ]);

    $this->actingAs($user)
        ->post(route('servers.snapshots.store', $server), [
            'name' => 'pre-upgrade-snap',
        ])
        ->assertRedirect();

    Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/droplets/998877/actions')
        && $req['type'] === 'snapshot'
        && $req['name'] === 'pre-upgrade-snap');

    $snapshot = ServerSnapshot::query()->where('server_id', $server->id)->first();
    expect($snapshot)->not->toBeNull()
        ->and($snapshot->name)->toBe('pre-upgrade-snap');

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('servers/show')
            ->has('snapshots', 1)
            ->where('snapshots.0.name', 'pre-upgrade-snap')
            ->has('backupSchedules', 0)
        );

    $this->actingAs($user)
        ->delete(route('servers.snapshots.destroy', [$server, $snapshot]))
        ->assertRedirect();

    expect(ServerSnapshot::query()->whereKey($snapshot->id)->exists())->toBeFalse();
});

test('project owner can move server and attached resources to another owned project', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $sourceTeam = $user->currentTeam;

    $targetTeam = Team::factory()->create([
        'owner_id' => $user->id,
        'name' => 'Cloudpress',
        'personal_team' => false,
    ]);

    $foreignOwner = User::factory()->withPersonalTeam()->create();
    $foreignTeam = $foreignOwner->currentTeam;

    $server = Server::factory()->create([
        'team_id' => $sourceTeam->id,
        'status' => ServerStatus::Ready,
        'mode' => ServerMode::Byo,
    ]);

    $app = Application::factory()->create([
        'team_id' => $sourceTeam->id,
        'server_id' => $server->id,
        'type' => AppType::Laravel,
    ]);

    $domain = Domain::query()->create([
        'team_id' => $sourceTeam->id,
        'application_id' => $app->id,
        'hostname' => 'moved.example.test',
        'kind' => 'custom',
        'certificate_status' => 'issued',
    ]);

    $db = DatabaseInstance::query()->create([
        'team_id' => $sourceTeam->id,
        'server_id' => $server->id,
        'name' => 'app_db',
        'engine' => 'mysql',
    ]);

    // Reject moving to a team not owned by the user.
    $this->actingAs($user)
        ->post(route('dashboard.move-resources'), [
            'server_ulids' => [$server->ulid],
            'target_team_ulid' => $foreignTeam->ulid,
        ])
        ->assertSessionHasErrors('target_team_ulid');

    // Move to another owned project.
    $this->actingAs($user)
        ->post(route('dashboard.move-resources'), [
            'server_ulids' => [$server->ulid],
            'target_team_ulid' => $targetTeam->ulid,
        ])
        ->assertRedirect();

    expect(Server::withoutTeamScope()->findOrFail($server->id)->team_id)->toBe($targetTeam->id)
        ->and(Application::withoutTeamScope()->findOrFail($app->id)->team_id)->toBe($targetTeam->id)
        ->and(Domain::withoutTeamScope()->findOrFail($domain->id)->team_id)->toBe($targetTeam->id)
        ->and(DatabaseInstance::withoutTeamScope()->findOrFail($db->id)->team_id)->toBe($targetTeam->id);
});

test('databases index exposes ready servers, verifies server connection, and links database to app', function () {
    $ssh = FakeSshService::install();
    $ssh->respondTo('/information_schema\.schemata/', new CommandResult(
        0,
        "VER:8.0.41-0ubuntu0.24.04.1\nDB:shop\nSTATS:4:1.25\n",
        false,
    ));

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $server = Server::factory()->ready()->create([
        'team_id' => $team->id,
        'name' => 'we2',
        'ipv4' => '164.92.209.25',
    ]);

    $db = DatabaseInstance::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'shop',
        'engine' => 'mysql',
    ]);

    $app = Application::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'Storefront',
        'slug' => 'storefront',
        'type' => AppType::Laravel,
        'source' => 'git',
    ]);

    // 1. /databases lists ready servers (Gate::allows('create', [DatabaseInstance::class, $s])) and apps
    $this->actingAs($user)
        ->get(route('databases.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('databases/index')
            ->has('databases', 1)
            ->where('databases.0.name', 'shop')
            ->where('databases.0.serverIpv4', '164.92.209.25')
            ->has('servers', 1)
            ->where('servers.0.name', 'we2')
            ->has('servers.0.apps', 1)
        );

    // 2. Live connection verification over SSH
    $this->actingAs($user)
        ->postJson(route('servers.databases.test', [$server, $db]))
        ->assertOk()
        ->assertJson([
            'connected' => true,
            'engineVersion' => '8.0.41-0ubuntu0.24.04.1',
            'tables' => 4,
            'sizeMb' => '1.25',
        ]);

    // 3. One-click Connect App auto-creates DB user + writes DB_* & DATABASE_URL env vars
    $this->actingAs($user)
        ->post(route('servers.databases.connect-app', [$server, $db]), [
            'application_ulid' => $app->ulid,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $vars = $app->production()->variables()->get()->mapWithKeys(fn ($v) => [$v->key => $v->value])->all();

    expect($vars)->toHaveKeys(['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DATABASE_URL'])
        ->and($vars['DB_CONNECTION'])->toBe('mysql')
        ->and($vars['DB_HOST'])->toBe('127.0.0.1')
        ->and($vars['DB_PORT'])->toBe('3306')
        ->and($vars['DB_DATABASE'])->toBe('shop')
        ->and($vars['DB_USERNAME'])->toStartWith('shop_storefront')
        ->and($vars['DB_PASSWORD'])->toHaveLength(32);
});

test('deployed template app supports live nginx settings sync, container inspection, power, logs, and console', function () {
    FakeDns::install();
    $ssh = FakeSshService::install();
    $ssh->respondTo('/---CONTAINERS---/', new CommandResult(
        0,
        "142M\n---CONTAINERS---\nc1a2b3\twordpress-app-wordpress-1\twordpress:6.7.1\tUp 2 hours\trunning\t127.0.0.1:10000->80/tcp\n",
        false,
    ));
    $ssh->respondTo('/docker compose -p .* logs/', new CommandResult(0, "AH00094: Command line: 'apache2 -D FOREGROUND'\n", false));
    $ssh->respondTo('/docker exec/', new CommandResult(0, "PHP 8.2.27 (cli)\n", false));

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $server = Server::factory()->ready()->create(['team_id' => $team->id, 'name' => 'we2']);
    $app = Application::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'wordpress',
        'slug' => 'wordpress',
        'type' => AppType::Docker,
        'source' => 'template',
        'repository_provider' => 'template',
    ]);
    app(CreatePlatformDomain::class)->handle($app);

    $deploy = Deployment::factory()->create(['application_id' => $app->id, 'team_id' => $team->id]);
    $deploy->forceFill(['status' => DeploymentStatus::Completed])->save();

    // 1. Update post-deployment settings (no branch/type required for template apps) and verify live Nginx sync
    $this->actingAs($user)
        ->patch(route('apps.update', $app), [
            'name' => 'WordPress Blog',
            'client_max_body_size' => '256m',
            'proxy_read_timeout' => 600,
            'force_https' => true,
            'security_headers' => true,
            'basic_auth_enabled' => true,
            'basic_auth_user' => 'editor',
            'basic_auth_password' => 'supersecret',
            'maintenance_mode' => false,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $app->refresh();
    expect($app->name)->toBe('WordPress Blog')
        ->and($app->client_max_body_size)->toBe('256m')
        ->and($app->proxy_read_timeout)->toBe(600)
        ->and($app->security_headers)->toBeTrue()
        ->and($app->basic_auth_enabled)->toBeTrue()
        ->and($app->basic_auth_user)->toBe('editor')
        ->and($app->basic_auth_password_hash)->not->toBeNull();

    $ssh->assertRanScriptContaining('htpasswd_file=');
    $ssh->assertRanScriptContaining('systemctl reload nginx');

    // 2. Runtime containers inspection
    $this->actingAs($user)
        ->getJson(route('apps.containers', $app))
        ->assertOk()
        ->assertJsonPath('diskUsage', '142M')
        ->assertJsonPath('containers.0.name', 'wordpress-app-wordpress-1')
        ->assertJsonPath('containers.0.state', 'running');

    // 3. Power restart
    $this->actingAs($user)
        ->post(route('apps.power', $app), ['action' => 'restart'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // 4. Runtime logs & Console
    $this->actingAs($user)
        ->getJson(route('apps.logs', ['app' => $app->ulid, 'source' => 'container']))
        ->assertOk()
        ->assertJsonPath('source', 'container');

    $this->actingAs($user)
        ->postJson(route('apps.console', $app), ['command' => 'php -v'])
        ->assertOk()
        ->assertJsonPath('exitCode', 0)
        ->assertJsonPath('output', "PHP 8.2.27 (cli)\n");

    // 5. Image & core update check + apply
    $ssh->respondTo('/docker buildx imagetools inspect/', new CommandResult(
        0,
        "wordpress-app-wordpress-1\twordpress:6.7.1-apache\tsha256:1111111111111111\tsha256:2222222222222222\n",
        false,
    ));

    $this->actingAs($user)
        ->getJson(route('apps.updates.check', $app))
        ->assertOk()
        ->assertJsonPath('updateAvailable', true)
        ->assertJsonPath('images.0.image', 'wordpress:6.7.1-apache')
        ->assertJsonPath('images.0.hasUpdate', true);

    $this->actingAs($user)
        ->post(route('apps.updates.apply', $app))
        ->assertRedirect()
        ->assertSessionHasNoErrors();
});

test('database can be deleted even when its parent server has already been deleted', function () {
    $ssh = FakeSshService::install();
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $server = Server::factory()->create([
        'team_id' => $team->id,
        'status' => ServerStatus::Deleted,
    ]);
    $server->delete();

    $db = DatabaseInstance::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'orphan_shop',
    ]);

    $this->actingAs($user)
        ->delete(route('servers.databases.destroy', [$server, $db]), ['confirm' => 'orphan_shop'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(DatabaseInstance::withoutTeamScope()->whereKey($db->id)->exists())->toBeFalse()
        ->and($ssh->scripts)->toBe([]);
});

test('app database provisioner auto-detects template compose credentials and auto-creates git app databases', function () {
    $ssh = FakeSshService::install();
    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $server = Server::factory()->ready()->create(['team_id' => $team->id, 'name' => 'uprenta']);

    // 1. Template compose auto-detection (Mautic-style compose)
    $compose = <<<'YAML'
services:
  web:
    image: mautic/mautic:5.2.1-apache
    environment:
      MAUTIC_DB_HOST: db
      MAUTIC_DB_NAME: mautic
      MAUTIC_DB_USER: mautic
      MAUTIC_DB_PASSWORD: "{{DB_PASSWORD}}"
  db:
    image: mysql:8.0.40
    environment:
      MYSQL_DATABASE: mautic
      MYSQL_USER: mautic
      MYSQL_PASSWORD: "{{DB_PASSWORD}}"
YAML;
    $detected = app(AppDatabaseProvisioner::class)->detectFromCompose($compose, ['DB_PASSWORD' => 'secret123']);
    expect($detected)->toBe([
        'connection' => 'mysql',
        'host' => 'db',
        'port' => 3306,
        'database' => 'mautic',
        'username' => 'mautic',
        'password' => 'secret123',
    ]);

    // 2. Git app auto-provision via endpoint + auto-detect for Laravel
    $app = Application::factory()->create([
        'team_id' => $team->id,
        'server_id' => $server->id,
        'name' => 'webdeb',
        'slug' => 'webdeb',
        'type' => AppType::Laravel,
        'source' => 'git',
    ]);

    $this->actingAs($user)
        ->post(route('apps.auto-database', $app))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $vars = $app->production()->variables()->get()->mapWithKeys(fn ($v) => [$v->key => $v->value])->all();
    expect($vars['DB_CONNECTION'])->toBe('mysql')
        ->and($vars['DB_HOST'])->toBe('127.0.0.1')
        ->and($vars['DB_PORT'])->toBe('3306')
        ->and($vars['DB_DATABASE'])->toBe('webdeb_db')
        ->and($vars['DB_USERNAME'])->toBe('webdeb_user')
        ->and($vars['DB_PASSWORD'])->toHaveLength(32)
        ->and($vars['DATABASE_URL'])->toContain('mysql://webdeb_user:');

    expect(DatabaseInstance::withoutTeamScope()->where('server_id', $server->id)->where('name', 'webdeb_db')->exists())->toBeTrue();
    $ssh->assertRanScriptContaining('CREATE DATABASE `webdeb_db`');
});

test('backups hub supports DigitalOcean/Hetzner OS snapshots, custom BYO SSH backups, and custom S3 destinations', function () {
    Http::fake([
        'api.digitalocean.com/v2/droplets/112233/actions' => Http::response([
            'action' => ['id' => 1, 'status' => 'in-progress', 'type' => 'snapshot'],
        ], 201),
        'minio.example.test/*' => Http::response('', 200),
    ]);
    $ssh = FakeSshService::install();

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;

    $account = ProviderAccount::query()->create([
        'team_id' => $team->id,
        'type' => ProviderType::DigitalOcean,
        'name' => 'DO Prod',
        'credentials' => ['token' => 'dop_v1_test'],
    ]);

    $doServer = Server::factory()->create([
        'team_id' => $team->id,
        'provider_account_id' => $account->id,
        'provider_type' => ProviderType::DigitalOcean,
        'provider_server_id' => '112233',
        'mode' => ServerMode::OwnProvider,
        'status' => ServerStatus::Ready,
    ]);

    $byoServer = Server::factory()->ready()->create([
        'team_id' => $team->id,
        'mode' => ServerMode::Byo,
        'name' => 'custom-ubuntu',
    ]);

    // 1. DigitalOcean OS Snapshot via /backups/snapshots
    $this->actingAs($user)
        ->post(route('backups.snapshots.store'), [
            'server_ulid' => $doServer->ulid,
            'name' => 'do-os-copy',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    Http::assertSent(fn (HttpClientRequest $req) => str_contains($req->url(), '/droplets/112233/actions')
        && $req['type'] === 'snapshot'
        && $req['name'] === 'do-os-copy');

    // 2. Custom BYO SSH OS Snapshot via /backups/snapshots
    $this->actingAs($user)
        ->post(route('backups.snapshots.store'), [
            'server_ulid' => $byoServer->ulid,
            'name' => 'byo-os-copy',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(ServerSnapshot::query()->count())->toBe(2)
        ->and($ssh->commands)->not->toBeEmpty();

    // 3. Custom S3-compatible destination (saving checks it can write: the PUT/DELETE probe hits the Http fake)
    \App\Domains\Domains\Services\FakeDnsResolver::install()->set('minio.example.test', ['93.184.216.34']);
    $this->actingAs($user)
        ->post(route('backups.destinations.store'), [
            'name' => 'MinIO Lab',
            'driver' => 'custom',
            'bucket' => 'backups',
            'endpoint' => 'https://minio.example.test',
            'access_key' => 'ak_test',
            'secret_key' => 'sk_test',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('backups.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('backups/index')
            ->has('snapshots', 2)
            ->has('destinations', 1)
        );
});

test('domains page exposes applications and supports SSL issuance and connection test', function () {
    Queue::fake();
    Http::fake();
    FakeDns::install();

    $user = User::factory()->withPersonalTeam()->create();
    $team = $user->currentTeam;
    $server = Server::factory()->ready()->create(['team_id' => $team->id, 'ipv4' => '159.223.5.92']);
    $app = Application::factory()->create(['team_id' => $team->id, 'server_id' => $server->id, 'name' => 'mautic']);

    $domain = Domain::query()->create([
        'team_id' => $team->id,
        'application_id' => $app->id,
        'hostname' => 'mautic.159-223-5-92.sslip.io',
        'kind' => 'platform',
        'verified_at' => now(),
        'certificate_status' => 'failed',
        'failure_reason' => 'ACME timeout',
    ]);

    $this->actingAs($user)
        ->get(route('domains.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('domains/index')
            ->has('domains', 1)
            ->has('applications', 1)
        );

    $this->actingAs($user)
        ->post(route('apps.domains.ssl', [$app, $domain]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($domain->fresh()->certificate_status)->toBe('pending')
        ->and($domain->fresh()->failure_reason)->toBeNull();
    Queue::assertPushed(IssueCertificate::class);

    $this->actingAs($user)
        ->postJson(route('apps.domains.test', [$app, $domain]))
        ->assertOk()
        ->assertJsonPath('serverIp', '159.223.5.92');
});

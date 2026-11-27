<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = $this->owner->currentTeam;
    $this->server = Server::factory()->ready()->create([
        'team_id' => $this->team->id,
        'name' => 'app-1',
        'ipv4' => '203.0.113.10',
    ]);
});

it('detects connected apps via DB_DATABASE and DATABASE_URL on both /databases and /servers/{server}', function () {
    $mysqlDb = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'shared_db',
        'engine' => DatabaseEngine::MySql,
    ]);
    $pgDb = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'shared_db',
        'engine' => DatabaseEngine::PostgreSql,
    ]);

    $mysqlApp = Application::factory()->create([
        'team_id' => $this->team->id,
        'server_id' => $this->server->id,
        'name' => 'Laravel Shop',
        'slug' => 'laravel-shop',
        'type' => AppType::Laravel,
    ]);
    $mysqlApp->production()->variables()->createMany([
        ['key' => 'DB_CONNECTION', 'value' => 'mysql'],
        ['key' => 'DB_DATABASE', 'value' => 'shared_db'],
    ]);

    $pgApp = Application::factory()->create([
        'team_id' => $this->team->id,
        'server_id' => $this->server->id,
        'name' => 'Node Analytics',
        'slug' => 'node-analytics',
        'type' => AppType::Node,
    ]);
    $pgApp->production()->variables()->create([
        'key' => 'DATABASE_URL',
        'value' => 'postgresql://analytics:secret@127.0.0.1:5432/shared_db',
    ]);

    $this->actingAs($this->owner)
        ->get(route('databases.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('databases/index')
            ->has('databases', 2)
            ->where('databases.0.connectedApps', fn ($apps) => count($apps) === 1 && $apps[0]['ulid'] === $mysqlApp->ulid && $apps[0]['name'] === 'Laravel Shop')
            ->where('databases.1.connectedApps', fn ($apps) => count($apps) === 1 && $apps[0]['ulid'] === $pgApp->ulid && $apps[0]['name'] === 'Node Analytics')
        );

    $this->actingAs($this->owner)
        ->get("/servers/{$this->server->ulid}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('databases', 2)
            ->where('databases.0.ulid', $mysqlDb->ulid)
            ->where('databases.0.connectedApps.0.ulid', $mysqlApp->ulid)
            ->where('databases.1.ulid', $pgDb->ulid)
            ->where('databases.1.connectedApps.0.ulid', $pgApp->ulid)
        );
});

it('returns table count and database size for MySQL and PostgreSQL testConnection', function () {
    $mysqlDb = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'shop',
        'engine' => DatabaseEngine::MySql,
    ]);
    $pgDb = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'analytics',
        'engine' => DatabaseEngine::PostgreSql,
    ]);

    $this->ssh->respondTo('/mysql --protocol=socket/', new CommandResult(0, "VER:8.0.41\nDB:shop\nSTATS:12:4.50\n", false));
    $this->ssh->respondTo('/sudo -u postgres psql/', new CommandResult(0, "VER:16.4\nDB:analytics\nSTATS:0:9.75\nTABLES:7\n", false));

    $this->actingAs($this->owner)
        ->postJson(route('servers.databases.test', [$this->server, $mysqlDb]))
        ->assertOk()
        ->assertJson([
            'connected' => true,
            'engineVersion' => '8.0.41',
            'tables' => 12,
            'sizeMb' => '4.50',
        ]);

    $this->actingAs($this->owner)
        ->postJson(route('servers.databases.test', [$this->server, $pgDb]))
        ->assertOk()
        ->assertJson([
            'connected' => true,
            'engineVersion' => '16.4',
            'tables' => 7,
            'sizeMb' => '9.75',
        ]);
});

it('disconnects an application from a database and removes injected env vars', function () {
    $db = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'shop',
        'engine' => DatabaseEngine::MySql,
    ]);
    $app = Application::factory()->create([
        'team_id' => $this->team->id,
        'server_id' => $this->server->id,
        'name' => 'Storefront',
        'slug' => 'storefront',
        'type' => AppType::Laravel,
    ]);

    $this->actingAs($this->owner)
        ->post(route('servers.databases.connect-app', [$this->server, $db]), [
            'application_ulid' => $app->ulid,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($app->production()->variables()->whereIn('key', ['DB_DATABASE', 'DATABASE_URL'])->count())->toBe(2);

    $this->actingAs($this->owner)
        ->post(route('servers.databases.disconnect-app', [$this->server, $db]), [
            'application_ulid' => $app->ulid,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($app->production()->variables()->whereIn('key', ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DATABASE_URL'])->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'database.disconnected_from_app')->exists())->toBeTrue();
});

it('triggers an on-server compressed backup for MySQL and PostgreSQL and blocks viewers', function () {
    $mysqlDb = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'shop',
        'engine' => DatabaseEngine::MySql,
    ]);
    $pgDb = DatabaseInstance::factory()->create([
        'server_id' => $this->server->id,
        'team_id' => $this->team->id,
        'name' => 'analytics',
        'engine' => DatabaseEngine::PostgreSql,
    ]);

    $this->ssh->respondTo('/mysqldump/', new CommandResult(0, "BACKUP:/var/backups/upentra/databases/shop_20261127_010000.sql.gz:20480\n", false));
    $this->ssh->respondTo('/pg_dump/', new CommandResult(0, "BACKUP:/var/backups/upentra/databases/analytics_20261127_010000.sql.gz:40960\n", false));

    $this->actingAs(serverMember($this->server, TeamRole::Viewer))
        ->postJson(route('servers.databases.backup', [$this->server, $mysqlDb]))
        ->assertForbidden();

    $this->actingAs($this->owner)
        ->postJson(route('servers.databases.backup', [$this->server, $mysqlDb]))
        ->assertOk()
        ->assertJson([
            'ok' => true,
            'path' => '/var/backups/upentra/databases/shop_20261127_010000.sql.gz',
            'bytes' => 20480,
        ]);

    $this->actingAs($this->owner)
        ->postJson(route('servers.databases.backup', [$this->server, $pgDb]))
        ->assertOk()
        ->assertJson([
            'ok' => true,
            'path' => '/var/backups/upentra/databases/analytics_20261127_010000.sql.gz',
            'bytes' => 40960,
        ]);

    expect(AuditLog::query()->where('action', 'database.backed_up')->count())->toBe(2);
});

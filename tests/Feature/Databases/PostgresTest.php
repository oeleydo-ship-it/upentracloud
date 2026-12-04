<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\DatabaseSql;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
});

function pgScripts(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

function installedPostgres(Server $server): Server
{
    $server->forceFill(['postgres_installed_at' => now()])->save();

    return $server;
}

it('refuses PostgreSQL databases and users until PostgreSQL is installed', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop', 'engine' => 'postgresql'])
        ->assertSessionHasErrors(['name' => 'Install PostgreSQL on this server first.']);
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users", ['username' => 'shop_app', 'engine' => 'postgresql', 'databases' => []])
        ->assertSessionHasErrors(['username' => 'Install PostgreSQL on this server first.']);

    expect($this->ssh->scripts)->toBe([]);
});

it('installs PostgreSQL as a task and records when it finished', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/postgres")->assertRedirect()->assertSessionHasNoErrors();

    expect($this->server->fresh()->postgres_installed_at)->not->toBeNull()
        ->and(ServerTask::query()->value('name'))->toBe('Install PostgreSQL')
        ->and(pgScripts($this->ssh))->toContain('apt-get install -y -q postgresql postgresql-contrib')
        ->toContain('systemctl enable --now postgresql')
        ->toContain('psql --version')
        ->and(AuditLog::query()->where('action', 'server.postgres_installed')->exists())->toBeTrue();
});

it('leaves PostgreSQL marked as not installed when the install fails', function () {
    $this->ssh->respondTo('/postgresql-contrib/', new CommandResult(100, "E: Unable to locate package\n", false));

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/postgres");

    expect($this->server->fresh()->postgres_installed_at)->toBeNull();
});

it('lets only server managers install PostgreSQL', function () {
    $this->actingAs(serverMember($this->server, TeamRole::Viewer))->post("/servers/{$this->server->ulid}/postgres")->assertForbidden();
    $this->actingAs($this->owner)->post('/servers/'.Server::factory()->ready()->create()->ulid.'/postgres')->assertNotFound();

    expect($this->ssh->scripts)->toBe([]);
});

it('creates and drops PostgreSQL databases with psql as the postgres user', function () {
    installedPostgres($this->server);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop', 'engine' => 'postgresql'])
        ->assertSessionHasNoErrors();
    $db = DatabaseInstance::withoutTeamScope()->sole();
    expect($db->engine)->toBe(DatabaseEngine::PostgreSql)
        ->and(pgScripts($this->ssh))->toContain('sudo -u postgres psql -v ON_ERROR_STOP=1')
        ->toContain('CREATE DATABASE "shop" OWNER postgres;')
        ->not->toContain('NOT EXISTS')
        ->toContain('REVOKE ALL ON DATABASE "shop" FROM PUBLIC;');

    $this->actingAs($this->owner)->delete("/servers/{$this->server->ulid}/databases/{$db->ulid}", ['confirm' => 'shop'])
        ->assertSessionHasNoErrors();
    expect(pgScripts($this->ssh))->toContain('DROP DATABASE IF EXISTS "shop" WITH (FORCE);')
        ->and(DatabaseInstance::withoutTeamScope()->count())->toBe(0);
});

it('creates PostgreSQL roles with grants on chosen databases and their public schema', function () {
    installedPostgres($this->server);
    $shop = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop', 'engine' => DatabaseEngine::PostgreSql]);
    DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'blog', 'engine' => DatabaseEngine::PostgreSql]);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users", [
        'username' => 'shop_app', 'engine' => 'postgresql', 'databases' => [$shop->ulid],
    ])->assertSessionHasNoErrors();

    $user = DatabaseUser::withoutTeamScope()->sole();
    $script = pgScripts($this->ssh);
    expect($user->engine)->toBe(DatabaseEngine::PostgreSql)
        ->and($script)->toContain('CREATE ROLE "shop_app" LOGIN;')
        ->toMatch('/ALTER ROLE "shop_app" LOGIN PASSWORD \'SCRAM-SHA-256\$4096:[A-Za-z0-9+\/=]+\$[A-Za-z0-9+\/=]+:[A-Za-z0-9+\/=]+\';/')
        ->not->toContain($user->password)
        ->not->toContain('NOT EXISTS')
        ->toContain('GRANT ALL PRIVILEGES ON DATABASE "shop" TO "shop_app";')
        ->toContain('GRANT ALL ON SCHEMA public TO "shop_app";')
        ->toContain('REVOKE ALL PRIVILEGES ON DATABASE "blog" FROM "shop_app";')
        ->toContain("-d 'shop'");
});

it('rotates and deletes PostgreSQL roles', function () {
    installedPostgres($this->server);
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app', 'engine' => DatabaseEngine::PostgreSql]);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users/{$user->ulid}/rotate")->assertSessionHasNoErrors();
    expect(pgScripts($this->ssh))->toContain('ALTER ROLE "shop_app" LOGIN PASSWORD \'SCRAM-SHA-256$4096:')
        ->not->toContain($user->fresh()->password);

    $this->actingAs($this->owner)->delete("/servers/{$this->server->ulid}/database-users/{$user->ulid}", ['confirm' => 'shop_app'])->assertSessionHasNoErrors();
    expect(pgScripts($this->ssh))->toContain('DROP ROLE IF EXISTS "shop_app";')
        ->and(DatabaseUser::withoutTeamScope()->count())->toBe(0);
});

it('builds SCRAM verifiers that PostgreSQL can check passwords against', function () {
    $verifier = DatabaseSql::scramVerifier('pencil', base64_decode('JyCs7WyZzd2W9vvsUdC3fg=='));

    // Known answer: what PostgreSQL 16 itself stored for "pencil" with this salt (pg_authid.rolpassword).
    expect($verifier)->toBe('SCRAM-SHA-256$4096:JyCs7WyZzd2W9vvsUdC3fg==$5UdEXC9Hb/AzlgGwK14NZ+8W7b0l7gBxqg5HiZ5pFw8=:Ysb4iunbjCDv7y7882Ws+XHuyVM4QRmfJ2guXVW3nZQ=');
});

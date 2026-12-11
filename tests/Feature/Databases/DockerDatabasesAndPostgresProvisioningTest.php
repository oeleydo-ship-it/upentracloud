<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\Steps\MarkServerReady;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\OperatePresenter;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('shows Docker and Marketplace app databases on the server Databases tab and global Databases page', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create([
        'team_id' => $owner->current_team_id,
        'name' => 'webserve',
    ]);

    $wp = Application::factory()->create([
        'team_id' => $server->team_id,
        'server_id' => $server->id,
        'name' => 'wordpress',
        'slug' => 'wordpress',
        'source' => 'template',
        'type' => AppType::Docker,
        'detected_type' => AppType::Docker,
    ]);
    $wpEnv = $wp->production();
    foreach ([
        'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => 'wordpress',
        'DB_HOST' => 'db',
        'DB_PORT' => '3306',
        'DB_USERNAME' => 'wordpress',
    ] as $k => $v) {
        EnvironmentVariable::query()->updateOrCreate(['environment_id' => $wpEnv->id, 'key' => $k], ['value' => $v]);
    }

    $pgApp = Application::factory()->create([
        'team_id' => $server->team_id,
        'server_id' => $server->id,
        'name' => 'analytics',
        'slug' => 'analytics',
        'source' => 'template',
        'type' => AppType::Docker,
        'detected_type' => AppType::Docker,
    ]);
    $pgEnv = $pgApp->production();
    EnvironmentVariable::query()->updateOrCreate(
        ['environment_id' => $pgEnv->id, 'key' => 'DATABASE_URL'],
        ['value' => 'postgres://pguser:secret@pg-db:5432/analytics_db'],
    );

    $rows = app(OperatePresenter::class)->databases($server);
    expect($rows)->toHaveCount(2);

    $wpRow = collect($rows)->firstWhere('name', 'wordpress');
    expect($wpRow)->not->toBeNull()
        ->and($wpRow['managedBy'])->toBe('docker')
        ->and($wpRow['engine'])->toBe('mysql')
        ->and($wpRow['engineLabel'])->toBe('MySQL (Docker)')
        ->and($wpRow['host'])->toBe('db')
        ->and($wpRow['port'])->toBe(3306)
        ->and($wpRow['users'])->toBe(['wordpress'])
        ->and($wpRow['connectedApps'][0]['ulid'])->toBe($wp->ulid);

    $pgRow = collect($rows)->firstWhere('name', 'analytics_db');
    expect($pgRow)->not->toBeNull()
        ->and($pgRow['managedBy'])->toBe('docker')
        ->and($pgRow['engine'])->toBe('postgresql')
        ->and($pgRow['engineLabel'])->toBe('PostgreSQL (Docker)')
        ->and($pgRow['host'])->toBe('pg-db')
        ->and($pgRow['port'])->toBe(5432)
        ->and($pgRow['users'])->toBe(['pguser']);

    $this->actingAs($owner)
        ->get('/databases')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('databases/index')
            ->has('databases', 2)
        );
});

it('installs PostgreSQL in provision.sh and marks postgres_installed_at when server becomes ready', function () {
    $script = app(ScriptRenderer::class)->render('provision', [
        'serverName' => 'web-pg',
        'publicKey' => 'ssh-ed25519 AAAA test',
        'sshPort' => 22,
    ]);

    expect($script)
        ->toContain("echo '::step:: postgresql'")
        ->toContain('postgresql postgresql-contrib')
        ->toContain('systemctl enable --now postgresql');

    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->create([
        'team_id' => $owner->current_team_id,
        'status' => ServerStatus::Provisioning,
        'postgres_installed_at' => null,
    ]);

    (new MarkServerReady($server->id))->handle();

    $server->refresh();
    expect($server->status)->toBe(ServerStatus::Ready)
        ->and($server->postgres_installed_at)->not->toBeNull();
});

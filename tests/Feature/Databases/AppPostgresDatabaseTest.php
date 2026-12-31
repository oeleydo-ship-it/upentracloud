<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\CloneApplicationJob;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/** Laravel's own .env.example: SQLite, with the other DB_* lines commented out. */
const LARAVEL_ENV_EXAMPLE = "APP_NAME=Laravel\nDB_CONNECTION=sqlite\n# DB_HOST=127.0.0.1\n# DB_PORT=3306\n# DB_DATABASE=laravel\n# DB_USERNAME=root\n# DB_PASSWORD=\n";

beforeEach(function () {
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'postgres_installed_at' => now()]);
});

function pgServerResponses(FakeSshService $ssh, string $envExample = LARAVEL_ENV_EXAMPLE): void
{
    $ssh->respondTo('/git clone/', new CommandResult(0, "::sha:: 3f2a9c1d\n::message:: Ship it\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n::envexample:: ".base64_encode($envExample)."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
}

function pgApp(object $test, array $attributes = []): Application
{
    $app = Application::factory()->type(AppType::Laravel)->create(['server_id' => $test->server->id, 'team_id' => $test->server->team_id, 'name' => 'shop', 'slug' => 'shop']);
    $app->forceFill(['database_choice' => 'postgresql', ...$attributes])->save();

    return $app;
}

function pgDeploy(object $test, Application $app): Deployment
{
    return app(QueueDeployment::class)->handle($app->fresh(), 'manual', $test->owner)->refresh();
}

/** @return array<string, string> */
function pgEnv(Application $app): array
{
    return $app->production()->variables()->get()->mapWithKeys(fn ($v) => [$v->key => (string) $v->value])->all();
}

function pgScriptIndex(FakeSshService $ssh, string $needle): int
{
    $index = collect($ssh->scripts)->search(fn (array $s) => str_contains($s['script'], $needle));

    return $index === false ? -1 : $index;
}

/* ---------------------------------------------------------------- create */

function pgAppInput(Server $server, array $overrides = []): array
{
    return ['name' => 'shop', 'server' => $server->ulid, 'type' => 'laravel', 'repository_url' => 'https://github.com/acme/shop.git', 'branch' => 'main', ...$overrides];
}

it('stores the database chosen when an app is created', function (string $database) {
    $this->actingAs($this->owner)->post('/apps', pgAppInput($this->server, ['database' => $database]))->assertSessionHasNoErrors()->assertRedirect();

    expect(Application::withoutTeamScope()->sole()->database_choice)->toBe($database);
})->with(['postgresql', 'mysql']);

it('requires PostgreSQL or MySQL for a Laravel or auto-detected app', function (string $type, array $database) {
    $this->actingAs($this->owner)->post('/apps', pgAppInput($this->server, ['type' => $type, ...$database]))
        ->assertSessionHasErrors(['database' => 'Choose PostgreSQL or MySQL.']);

    expect(Application::withoutTeamScope()->exists())->toBeFalse();
})->with(['laravel', 'auto'])->with(['missing' => [[]], 'empty' => [['database' => null]], 'none' => [['database' => 'none']]]);

it('does not ask other kinds of app for a database', function () {
    $this->actingAs($this->owner)->post('/apps', pgAppInput($this->server, ['type' => 'static', 'database' => null]))->assertSessionHasNoErrors();

    expect(Application::withoutTeamScope()->sole()->database_choice)->toBeNull();
});

it('refuses a database engine it does not know', function () {
    $this->actingAs($this->owner)->post('/apps', pgAppInput($this->server, ['database' => 'oracle']))->assertSessionHasErrors('database');
});

it('tells someone who may not manage databases what to do when the server has no PostgreSQL', function () {
    $this->server->forceFill(['postgres_installed_at' => null])->save();
    $member = serverMember($this->server, TeamRole::Developer);
    $this->owner->currentTeam->members()->updateExistingPivot($member->id, ['permissions' => ['manage_applications', 'view_resources']]);

    $this->actingAs($member->fresh())->post('/apps', pgAppInput($this->server, ['database' => 'postgresql']))
        ->assertSessionHasErrors(['database' => "PostgreSQL isn't installed on {$this->server->name}. Ask someone who manages its databases to install it from the server's Databases tab, or choose another database."]);

    expect(Application::withoutTeamScope()->exists())->toBeFalse();
});

it('tells the create page which servers have PostgreSQL', function () {
    $this->server->forceFill(['postgres_installed_at' => null])->save();

    $this->actingAs($this->owner)->get('/apps/create')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('servers.0.postgresInstalled', false)
        ->where('servers.0.canInstallPostgres', true));
});

/* ---------------------------------------------------------------- deploy */

it('creates the PostgreSQL database and writes the .env before the first migrate', function () {
    pgServerResponses($this->ssh);
    $app = pgApp($this);

    $deployment = pgDeploy($this, $app);

    expect($deployment->failure_reason)->toBeNull()->and($deployment->status)->toBe(DeploymentStatus::Completed);

    $db = DatabaseInstance::withoutTeamScope()->sole();
    $user = DatabaseUser::withoutTeamScope()->sole();
    expect($db->engine)->toBe(DatabaseEngine::PostgreSql)
        ->and($db->application_id)->toBe($app->id)
        ->and($user->application_id)->toBe($app->id)
        ->and(strlen($user->password))->toBe(32);

    // The file on the server, not just the panel's rows: no commented-out or SQLite leftovers.
    $env = $this->ssh->files["/root/.upentra/uploads/{$deployment->ulid}.env"];
    expect($env)->toContain('DB_CONNECTION="pgsql"')
        ->toContain('DB_HOST="127.0.0.1"')
        ->toContain('DB_PORT="5432"')
        ->toContain('DB_DATABASE="'.$db->name.'"')
        ->toContain('DB_USERNAME="'.$user->username.'"')
        ->toContain('DB_PASSWORD="'.$user->password.'"')
        ->not->toContain('sqlite')->not->toContain('#');
    expect(substr_count($env, 'DB_CONNECTION='))->toBe(1);

    $created = pgScriptIndex($this->ssh, 'CREATE DATABASE "'.$db->name.'"');
    $migrated = pgScriptIndex($this->ssh, 'artisan migrate --force');
    $envWritten = collect($this->ssh->scripts)->keys()->filter(fn (int $i) => str_contains($this->ssh->scripts[$i]['script'], '/shared/.env') && str_contains($this->ssh->scripts[$i]['script'], 'install -o upentra'))->last();
    expect($created)->toBeGreaterThan(-1)->and($envWritten)->toBeGreaterThan($created)->and($migrated)->toBeGreaterThan($envWritten);
});

it('never puts the PostgreSQL password in a script, a task or the deploy output', function () {
    pgServerResponses($this->ssh);
    pgDeploy($this, pgApp($this));

    $password = DatabaseUser::withoutTeamScope()->sole()->password;
    $seen = collect($this->ssh->scripts)->pluck('script')->implode("\n")
        .DeploymentStage::query()->pluck('output')->implode("\n")
        .ServerTask::query()->get()->toJson();

    expect($seen)->not->toContain($password);
});

it('keeps the same database and password on a redeploy', function () {
    pgServerResponses($this->ssh);
    $app = pgApp($this);
    pgDeploy($this, $app);
    $before = pgEnv($app);
    $this->ssh->scripts = [];

    $second = pgDeploy($this, $app);

    expect($second->status)->toBe(DeploymentStatus::Completed)
        ->and(pgEnv($app))->toBe($before)
        ->and(DatabaseInstance::withoutTeamScope()->count())->toBe(1)
        ->and(pgScriptIndex($this->ssh, 'CREATE '))->toBe(-1)
        ->and(pgScriptIndex($this->ssh, 'ALTER ROLE'))->toBe(-1);
});

it('puts the settings of the existing database back when they were removed, without a new password', function () {
    pgServerResponses($this->ssh);
    $app = pgApp($this);
    pgDeploy($this, $app);
    $before = pgEnv($app);
    $app->production()->variables()->where('key', 'like', 'D%')->delete();

    pgDeploy($this, $app);

    expect(pgEnv($app))->toEqualCanonicalizing($before)
        ->and(DatabaseInstance::withoutTeamScope()->count())->toBe(1);
});

it('leaves database settings the user entered alone', function (array $variables) {
    pgServerResponses($this->ssh);
    $app = pgApp($this);
    foreach ($variables as $key => $value) {
        $app->production()->variables()->create(['key' => $key, 'value' => $value]);
    }

    $deployment = pgDeploy($this, $app);

    expect($deployment->status)->toBe(DeploymentStatus::Completed)
        ->and(array_intersect_key(pgEnv($app), array_flip(['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DATABASE_URL', 'DB_URL'])))->toBe($variables)
        ->and(DatabaseInstance::withoutTeamScope()->exists())->toBeFalse()
        ->and(DeploymentStage::query()->pluck('output')->implode("\n"))->toContain('already has database settings');
})->with([
    'another host' => [['DB_HOST' => 'db.example.com']],
    'another engine' => [['DB_CONNECTION' => 'sqlite']],
    'another port' => [['DB_PORT' => '6432']],
    'a password' => [['DB_PASSWORD' => 'my-own-password']],
    'a connection URL' => [['DB_URL' => 'postgresql://me:secret-pass@db.example.com/shop']],
]);

it('still creates the database when the user only entered the defaults', function () {
    pgServerResponses($this->ssh);
    $app = pgApp($this);
    foreach (['DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'localhost', 'DB_PORT' => '5432', 'DB_PASSWORD' => ''] as $key => $value) {
        $app->production()->variables()->create(['key' => $key, 'value' => $value]);
    }

    pgDeploy($this, $app);

    expect(pgEnv($app)['DB_DATABASE'])->toBe('shop_db')->and(DatabaseInstance::withoutTeamScope()->count())->toBe(1);
});

it('creates no database when none was chosen', function () {
    pgServerResponses($this->ssh);
    $app = pgApp($this, ['database_choice' => 'none']);

    expect(pgDeploy($this, $app)->status)->toBe(DeploymentStatus::Completed)
        ->and(pgEnv($app))->not->toHaveKey('DB_DATABASE')
        ->and(DatabaseInstance::withoutTeamScope()->exists())->toBeFalse();
});

it('uses MySQL when that was chosen, whatever the repository says', function () {
    pgServerResponses($this->ssh, "DB_CONNECTION=pgsql\n");
    $app = pgApp($this, ['database_choice' => 'mysql']);
    pgDeploy($this, $app);

    expect(DatabaseInstance::withoutTeamScope()->sole()->engine)->toBe(DatabaseEngine::MySql)
        ->and(pgEnv($app)['DB_CONNECTION'])->toBe('mysql');
});

/* ----------------------------------------------------------- unhappy paths */

it('installs PostgreSQL first when the server has none', function () {
    pgServerResponses($this->ssh);
    $this->server->forceFill(['postgres_installed_at' => null])->save();

    $deployment = pgDeploy($this, pgApp($this));

    expect($deployment->status)->toBe(DeploymentStatus::Completed)
        ->and($this->server->fresh()->postgres_installed_at)->not->toBeNull()
        ->and(pgScriptIndex($this->ssh, 'apt-get install -y -q postgresql postgresql-contrib'))->toBeLessThan(pgScriptIndex($this->ssh, 'CREATE DATABASE'))
        ->and(ServerTask::query()->where('name', 'Install PostgreSQL')->exists())->toBeTrue()
        ->and(DeploymentStage::query()->pluck('output')->implode("\n"))->toContain('Installing PostgreSQL');
});

it('stops the deploy with a plain message when PostgreSQL cannot be installed', function () {
    pgServerResponses($this->ssh);
    $this->server->forceFill(['postgres_installed_at' => null])->save();
    $this->ssh->respondTo('/postgresql-contrib/', new CommandResult(100, "E: Unable to locate package\n", false));

    $app = pgApp($this);
    $deployment = pgDeploy($this, $app);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_reason)->toContain("PostgreSQL couldn't be installed on {$this->server->name}")->toContain('deploy again')
        ->and(pgScriptIndex($this->ssh, 'artisan migrate'))->toBe(-1)
        ->and(pgEnv($app))->not->toHaveKey('DB_DATABASE');
});

it('stops the deploy when the database cannot be created, and a later deploy works', function () {
    $this->ssh->respondTo('/CREATE DATABASE/', new CommandResult(3, "psql: error: connection refused\n", false));
    pgServerResponses($this->ssh);
    $app = pgApp($this);

    $failed = pgDeploy($this, $app);
    expect($failed->status)->toBe(DeploymentStatus::Failed)
        ->and($failed->failure_reason)->toContain("Couldn't create the PostgreSQL database")
        ->and(pgScriptIndex($this->ssh, 'artisan migrate'))->toBe(-1)
        ->and(DatabaseInstance::withoutTeamScope()->exists())->toBeFalse()
        ->and(pgEnv($app))->not->toHaveKey('DB_DATABASE');

    $this->ssh->clearResponses();
    pgServerResponses($this->ssh);
    expect(pgDeploy($this, $app)->status)->toBe(DeploymentStatus::Completed)
        ->and(pgEnv($app)['DB_CONNECTION'])->toBe('pgsql');
});

it('drops the new database again when its user cannot be created', function () {
    $this->ssh->respondTo('/CREATE ROLE/', new CommandResult(3, "ERROR\n", false));
    pgServerResponses($this->ssh);

    $deployment = pgDeploy($this, pgApp($this));

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and(pgScriptIndex($this->ssh, 'DROP DATABASE IF EXISTS'))->toBeGreaterThan(-1)
        ->and(DatabaseInstance::withoutTeamScope()->exists())->toBeFalse()
        ->and(DatabaseUser::withoutTeamScope()->exists())->toBeFalse();
});

it('picks another name when the server already has a database called that', function () {
    $this->ssh->respondTo('/CREATE DATABASE "shop_db"/', new CommandResult(3, "ERROR: database \"shop_db\" already exists\n", false));
    pgServerResponses($this->ssh);
    $app = pgApp($this);

    expect(pgDeploy($this, $app)->status)->toBe(DeploymentStatus::Completed)
        ->and(pgEnv($app)['DB_DATABASE'])->toMatch('/^shop_[a-z0-9]{4}_db$/')
        ->and(pgEnv($app)['DB_USERNAME'])->toMatch('/^shop_[a-z0-9]{4}_user$/');
});

/* ---------------------------------------------------------- PHP extension */

it('makes sure the site PHP version can talk to PostgreSQL before Composer runs', function () {
    pgServerResponses($this->ssh);
    pgDeploy($this, pgApp($this, ['php_version' => '8.2']));

    $check = pgScriptIndex($this->ssh, 'extension_loaded("pdo_pgsql")');
    expect($check)->toBeGreaterThan(-1)
        ->and($this->ssh->scripts[$check]['script'])->toContain("ver='8.2'")->toContain('php${ver}-pgsql')
        ->and($check)->toBeLessThan(pgScriptIndex($this->ssh, '"$COMPOSER_BIN" install'));
});

it('leaves the PHP extensions of MySQL sites alone', function () {
    pgServerResponses($this->ssh);
    pgDeploy($this, pgApp($this, ['database_choice' => 'mysql']));

    expect(pgScriptIndex($this->ssh, 'pdo_pgsql'))->toBe(-1);
});

it('explains a missing PHP version or extension', function (int $exit, string $reason) {
    $this->ssh->respondTo('/pdo_pgsql/', new CommandResult($exit, '', false));
    pgServerResponses($this->ssh);

    $deployment = pgDeploy($this, pgApp($this, ['php_version' => '8.2']));

    expect($deployment->status)->toBe(DeploymentStatus::Failed)->and($deployment->failure_reason)->toContain($reason);
})->with([
    'no PHP 8.2' => [89, "PHP 8.2 isn't installed"],
    'no extension' => [90, "PostgreSQL extension for PHP 8.2 couldn't be installed"],
]);

it('checks the extension of the new PHP version before a live site is switched to it', function () {
    $app = pgApp($this);
    $app->production()->variables()->create(['key' => 'DB_CONNECTION', 'value' => 'pgsql']);
    Deployment::factory()->create(['team_id' => $app->team_id, 'application_id' => $app->id, 'status' => DeploymentStatus::Completed]);
    $input = ['name' => 'shop', 'branch' => 'main', 'auto_deploy' => false, 'type' => 'laravel'];

    $this->actingAs($this->owner)->patch(route('apps.update', $app), [...$input, 'php_version' => '8.2'])->assertSessionHasNoErrors();
    expect(pgScriptIndex($this->ssh, "ver='8.2'"))->toBe(0)->and($this->ssh->scripts)->toHaveCount(2);

    $this->ssh->scripts = [];
    $this->ssh->respondTo('/pdo_pgsql/', new CommandResult(90, '', false));
    $this->actingAs($this->owner)->patch(route('apps.update', $app), [...$input, 'php_version' => '8.3'])->assertSessionHasErrors('settings');
    expect($this->ssh->scripts)->toHaveCount(1); // nginx still serves the site with the old version
});

it('renders an extension script that only installs what is missing', function () {
    $script = app(ScriptRenderer::class)->render('servers.ensure-php-pgsql', ['version' => '8.3']);

    expect($script)->toContain('set -euo pipefail')
        ->toContain("ver='8.3'")
        ->toContain('exit 89')->toContain('exit 90')
        ->toContain('apt-get install -y -qq "php${ver}-pgsql"')
        ->toContain('systemctl reload-or-restart "php${ver}-fpm"');
});

/* ------------------------------------------------------- staging and clone */

it('gives a staging site the same database engine as the live site', function (array $attributes, array $env, ?string $expected) {
    Queue::fake();
    onBusinessPlan($this->owner->currentTeam);
    $live = pgApp($this, ['repository_full_name' => null, ...$attributes]);
    foreach ($env as $key => $value) {
        $live->production()->variables()->create(['key' => $key, 'value' => $value]);
    }

    $this->actingAs($this->owner)->post(route('apps.staging.store', $live))->assertSessionHasNoErrors();

    $stage = Application::withoutTeamScope()->where('staging_for_id', $live->id)->sole();
    expect($stage->database_choice)->toBe($expected)->and($stage->production()->variables()->count())->toBe(0);
})->with([
    'chosen when created' => [['database_choice' => 'postgresql'], [], 'postgresql'],
    'connected later' => [['database_choice' => null], ['DB_CONNECTION' => 'pgsql'], 'postgresql'],
    'automatic' => [['database_choice' => null], [], null],
]);

it('keeps the database choice on a clone and checks the PHP extension on its server', function () {
    Queue::fake();
    $source = pgApp($this, ['php_version' => '8.3']);
    $source->production()->variables()->create(['key' => 'DB_CONNECTION', 'value' => 'pgsql']);

    $this->actingAs($this->owner)->post("/apps/{$source->ulid}/clone", ['name' => 'shop-two', 'server' => $this->server->ulid])->assertSessionHasNoErrors();
    expect(Application::withoutTeamScope()->where('name', 'shop-two')->sole()->database_choice)->toBe('postgresql');

    app()->call([Queue::pushed(CloneApplicationJob::class)->sole(), 'handle']);
    expect(pgScriptIndex($this->ssh, "ver='8.3'"))->toBeGreaterThan(-1);
});

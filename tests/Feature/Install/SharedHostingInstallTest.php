<?php

declare(strict_types=1);

use App\Domains\Platform\Install\DatabaseStatus;
use App\Domains\Platform\Install\EnvironmentFile;
use App\Domains\Platform\Install\InstallerEnvironment;
use App\Domains\Platform\Install\Requirements;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config(['install.assume_installed' => false]);
    Storage::fake('local');

    $this->tmp = storage_path('framework/testing/install-'.uniqid());
    File::ensureDirectoryExists($this->tmp);
});

afterEach(function (): void {
    File::deleteDirectory($this->tmp);
});

function fakeDatabaseStatus(string $status, int $pending = 0): void
{
    $mock = Mockery::mock(DatabaseStatus::class);
    $mock->shouldReceive('check')->andReturn(['status' => $status, 'error' => 'SQLSTATE[HY000] secret-host', 'pending' => $pending]);
    app()->instance(DatabaseStatus::class, $mock);
}

it('runs a fresh upload with no .env and no key on files, with a stable key', function (): void {
    app()->useEnvironmentPath($this->tmp);
    app()->useStoragePath($this->tmp);
    config(['app.key' => '', 'session.driver' => 'redis', 'cache.default' => 'redis']);

    InstallerEnvironment::apply(app());

    expect(config('install.needs_environment'))->toBeTrue()
        ->and(config('session.driver'))->toBe('file')
        ->and(config('cache.default'))->toBe('file')
        ->and(config('app.debug'))->toBeFalse()
        ->and(config('app.key'))->toStartWith('base64:')
        ->and(InstallerEnvironment::key(app()))->toBe(config('app.key'));
});

it('leaves installs configured by environment variables alone', function (): void {
    app()->useEnvironmentPath($this->tmp); // no .env file, but APP_KEY is set (Laravel Cloud, containers)
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'session.driver' => 'redis']);

    InstallerEnvironment::apply(app());

    expect(config('install.needs_environment'))->toBeNull()
        ->and(config('session.driver'))->toBe('redis');
});

it('writes a parseable .env and never overwrites one', function (): void {
    $file = new EnvironmentFile($this->tmp.'/.env');
    $db = ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'database' => 'cp_upentra', 'username' => 'cp_user', 'password' => 'p@ss"w$rd\\x #1'];

    $file->write($db, 'base64:abc=', 'https://panel.example.com/');

    $env = Dotenv::parse((string) file_get_contents($this->tmp.'/.env'));
    expect($env['DB_PASSWORD'])->toBe('p@ss"w$rd\\x #1')
        ->and($env['DB_DATABASE'])->toBe('cp_upentra')
        ->and($env['APP_KEY'])->toBe('base64:abc=')
        ->and($env['APP_URL'])->toBe('https://panel.example.com')
        ->and($env['APP_DEBUG'])->toBe('false')
        ->and($env['SESSION_DRIVER'])->toBe('file')
        ->and($env['QUEUE_CONNECTION'])->toBe('database');

    expect(fn () => $file->write($db, 'base64:other=', 'https://evil.example.com'))->toThrow(RuntimeException::class);
    expect(Dotenv::parse((string) file_get_contents($this->tmp.'/.env'))['APP_KEY'])->toBe('base64:abc=');
});

it('writes secure session settings, keeping cookies usable on a plain-http first install', function (string $url, string $secure): void {
    (new EnvironmentFile($this->tmp.'/.env'))->write(
        ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'database' => 'db', 'username' => 'u', 'password' => 'p'],
        'base64:abc=',
        $url,
    );

    $env = Dotenv::parse((string) file_get_contents($this->tmp.'/.env'));
    expect($env['SESSION_ENCRYPT'])->toBe('true')
        ->and($env['SESSION_SECURE_COOKIE'])->toBe($secure);
})->with([
    'https' => ['https://panel.example.com', 'true'],
    'http' => ['http://203.0.113.5', 'false'],
]);

it('refuses values with line breaks', function (): void {
    expect(fn () => EnvironmentFile::quote("x\nAPP_DEBUG=true"))->toThrow(RuntimeException::class);
});

it('lists the server requirements', function (): void {
    $names = array_column(app(Requirements::class)->checks(), 'name');

    expect($names)->toContain('mbstring', 'bootstrap/cache', 'pdo_mysql or pdo_pgsql');
});

it('shows the environment step with requirements on a fresh upload', function (): void {
    config(['install.needs_environment' => true]);

    $this->get('/install')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('install/index')
        ->where('step', 'environment')
        ->has('requirements.0.name'));
});

it('only accepts database details on a fresh upload', function (): void {
    $this->post('/install/environment', ['db_driver' => 'mysql'])->assertNotFound();
});

it('reports a database it cannot reach without writing .env', function (): void {
    config(['install.needs_environment' => true]);
    app()->useEnvironmentPath($this->tmp);

    $this->post('/install/environment', [
        'db_driver' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => 1,
        'db_database' => 'nope', 'db_username' => 'nope', 'db_password' => 'nope',
    ])->assertSessionHasErrors('db_host');

    expect(file_exists($this->tmp.'/.env'))->toBeFalse();
});

it('rejects hostile database fields', function (): void {
    config(['install.needs_environment' => true]);
    app()->useEnvironmentPath($this->tmp);

    $this->post('/install/environment', [
        'db_driver' => 'sqlite', 'db_host' => "localhost\nAPP_DEBUG=true", 'db_port' => 3306,
        'db_database' => 'x;drop', 'db_username' => 'u',
    ])->assertSessionHasErrors(['db_driver', 'db_host', 'db_database']);
});

it('hides connection errors unless debugging', function (): void {
    fakeDatabaseStatus(DatabaseStatus::UNREACHABLE);
    config(['app.debug' => false]);

    $this->get('/install')->assertInertia(fn (Assert $page) => $page
        ->where('step', 'database')
        ->where('databaseError', null));
});

it('offers to run migrations and runs them', function (): void {
    fakeDatabaseStatus(DatabaseStatus::UNMIGRATED, 42);

    $this->get('/install')->assertInertia(fn (Assert $page) => $page
        ->where('step', 'migrate')
        ->where('pendingMigrations', 42));

    $this->post('/install/migrate')->assertRedirect('/install');
});

it('refuses to migrate once the database is ready', function (): void {
    $this->post('/install/migrate')->assertNotFound();
});

it('refuses to create the super admin before the database is ready', function (): void {
    fakeDatabaseStatus(DatabaseStatus::UNMIGRATED, 3);

    $this->post('/install', ['app_name' => 'X', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'correct-horse-battery-1', 'password_confirmation' => 'correct-horse-battery-1'])->assertStatus(409);
});

it('reaches the account step on a migrated database', function (): void {
    $this->get('/install')->assertInertia(fn (Assert $page) => $page->where('step', 'account'));
});

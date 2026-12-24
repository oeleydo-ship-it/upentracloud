<?php

declare(strict_types=1);

namespace App\Domains\Databases\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Actions\CreateDatabase;
use App\Domains\Databases\Actions\CreateDatabaseUser;
use App\Domains\Databases\Actions\DeleteDatabase;
use App\Domains\Databases\Actions\InstallPostgres;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Auto-detects database requirements for both Marketplace templates and Git apps,
 * provisions server databases/users when needed, and populates DB_* environment variables.
 */
final class AppDatabaseProvisioner
{
    public function __construct(
        private readonly CreateDatabase $createDatabase,
        private readonly CreateDatabaseUser $createUser,
        private readonly DeleteDatabase $deleteDatabase,
        private readonly InstallPostgres $installPostgres,
    ) {}

    /**
     * Extracts database connection defaults from a Marketplace template's compose YAML
     * and stores missing DB_* keys in the app's production environment so installers
     * (e.g. Mautic, WordPress, Directus) have every credential visible in Environment.
     *
     * @param  array<string, string>  $values
     */
    public function syncTemplateDatabaseEnv(Application $app, Template $template, array $values): void
    {
        $detected = $this->detectFromCompose($template->docker_template, $values);
        if ($detected === null) {
            return;
        }

        $env = $app->production();
        $existing = $env->variables()->pluck('value', 'key')->all();

        $pairs = array_filter([
            'DB_CONNECTION' => $detected['connection'],
            'DB_HOST' => $detected['host'],
            'DB_PORT' => (string) $detected['port'],
            'DB_DATABASE' => $detected['database'],
            'DB_USERNAME' => $detected['username'],
            'DB_PASSWORD' => $detected['password'],
        ], fn (?string $v) => $v !== null && $v !== '');

        foreach ($pairs as $key => $value) {
            if (! array_key_exists($key, $existing)) {
                $env->variables()->create(['key' => $key, 'value' => $value]);
            }
        }
    }

    /**
     * Parses a compose YAML (including x-* anchors) for database credentials.
     *
     * @param  array<string, string>  $values
     * @return array{connection: string, host: string, port: int, database: string|null, username: string|null, password: string|null}|null
     */
    public function detectFromCompose(string $composeYaml, array $values = []): ?array
    {
        try {
            $parsed = Yaml::parse($composeYaml);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($parsed) || ! isset($parsed['services']) || ! is_array($parsed['services'])) {
            return null;
        }

        $dbServiceName = null;
        $dbEnv = [];
        $connection = null;
        $port = null;

        foreach ($parsed['services'] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            $image = strtolower((string) ($service['image'] ?? ''));
            $svcEnv = is_array($service['environment'] ?? null) ? $service['environment'] : [];

            if (str_contains($image, 'mysql') || str_contains($image, 'mariadb')) {
                $dbServiceName = (string) $name;
                $dbEnv = $svcEnv;
                $connection = 'mysql';
                $port = 3306;
                break;
            }

            if (str_contains($image, 'postgres')) {
                $dbServiceName = (string) $name;
                $dbEnv = $svcEnv;
                $connection = 'pgsql';
                $port = 5432;
                break;
            }
        }

        if ($dbServiceName === null || $connection === null || $port === null) {
            return null;
        }

        $allEnv = $dbEnv;
        foreach ($parsed['services'] as $service) {
            if (is_array($service) && is_array($service['environment'] ?? null)) {
                $allEnv = [...$service['environment'], ...$allEnv];
            }
        }

        $resolve = function (array $keys) use ($allEnv, $values): ?string {
            foreach ($keys as $k) {
                if (! array_key_exists($k, $allEnv)) {
                    continue;
                }
                $raw = (string) $allEnv[$k];
                $resolved = (string) preg_replace_callback('/\{\{\s*([A-Z0-9_]+)\s*\}\}/', function (array $m) use ($values): string {
                    return $values[$m[1]] ?? $m[0];
                }, $raw);
                if ($resolved !== '' && ! str_contains($resolved, '{{')) {
                    return $resolved;
                }
            }

            return null;
        };

        $host = $resolve(['MAUTIC_DB_HOST', 'WORDPRESS_DB_HOST', 'DB_HOST', 'DATABASE_HOST']) ?? $dbServiceName;
        $host = explode(':', $host)[0];

        $database = $resolve(['MYSQL_DATABASE', 'MARIADB_DATABASE', 'POSTGRES_DB', 'MAUTIC_DB_NAME', 'WORDPRESS_DB_NAME', 'DB_DATABASE']);
        $username = $resolve(['MYSQL_USER', 'MARIADB_USER', 'POSTGRES_USER', 'MAUTIC_DB_USER', 'WORDPRESS_DB_USER', 'DB_USERNAME']);
        $password = $resolve(['MYSQL_PASSWORD', 'MARIADB_PASSWORD', 'POSTGRES_PASSWORD', 'MAUTIC_DB_PASSWORD', 'WORDPRESS_DB_PASSWORD', 'DB_PASSWORD'])
            ?? ($values['DB_PASSWORD'] ?? null);

        return [
            'connection' => $connection,
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * Creates the database a Git app was given when it was created (or, on automatic, the one its
     * repository needs) with its own user, and fills in DB_*. Does nothing when the Environment
     * already has database settings, so a redeploy keeps the password and the user's own values win.
     *
     * @param  list<string>  $files
     * @param  array<string, mixed>|null  $package
     * @param  (callable(string): void)|null  $output  progress for the deploy log
     * @return array{database: string, username: string, engine: string}|null
     *
     * @throws ValidationException
     */
    public function provisionForGitApp(
        Application $app,
        AppType $type,
        array $files = [],
        ?array $package = null,
        string $envExample = '',
        ?User $by = null,
        ?callable $output = null,
    ): ?array {
        $chosen = DatabaseEngine::tryFrom((string) $app->database_choice);
        if ($app->database_choice === 'none' || ($chosen !== null && in_array($type, [AppType::Static, AppType::React], true))) {
            return null;
        }

        /** @var array<string, string> $existing */
        $existing = $app->production()->variables()->pluck('value', 'key')->all();
        $engine = $chosen ?? $this->detectEngineForGitApp($app, $type, $files, $package, $envExample);
        if ($engine === null) {
            return null;
        }

        if ($this->hasOwnSettings($app, $type, $engine, $existing)) {
            if ($chosen !== null && ! $this->ownsDatabase($app, $existing['DB_DATABASE'] ?? '')) {
                $output && $output("The Environment tab already has database settings, so no {$engine->label()} database was created.\n");
            }

            return null;
        }

        // Its settings were removed, or a deploy stopped before saving them: use the same database again.
        $attached = $this->reattach($app, $type, $engine);
        if ($attached !== null) {
            return $attached;
        }

        if ($chosen === DatabaseEngine::PostgreSql) {
            $this->ensurePostgres($app->server, $by, $output);
        }

        // Deploy-time provisioning: a deploy never fails on the database quota (it still counts).
        return $this->createAndAttach($app, $type, $engine, $by, enforcePlan: false);
    }

    /** Whether the app's Environment points it at PostgreSQL (Upentra's or the user's own). */
    public static function usesPostgres(Application $app): bool
    {
        $values = $app->production()->variables()->pluck('value', 'key');

        return $values->get('DB_CONNECTION') === 'pgsql'
            || preg_match('/^(pgsql|postgres|postgresql):/i', (string) ($values->get('DB_URL') ?: $values->get('DATABASE_URL'))) === 1;
    }

    /**
     * The database a new staging site gets: the live site's choice, or PostgreSQL when the live
     * site was connected to it later. Its first deploy creates a separate, empty database.
     */
    public static function choiceForStaging(Application $live): ?string
    {
        if ($live->database_choice !== null) {
            return $live->database_choice;
        }

        return $live->server->postgres_installed_at !== null && self::usesPostgres($live) ? DatabaseEngine::PostgreSql->value : null;
    }

    /**
     * Provisions a MySQL or PostgreSQL database on the app's server and injects DB_* into its .env.
     *
     * @return array{database: string, username: string, engine: string}
     *
     * @throws ValidationException
     */
    public function createAndAttach(Application $app, AppType $type, DatabaseEngine $engine, ?User $by = null, bool $enforcePlan = true): array
    {
        $base = preg_replace('/[^a-z0-9_]/', '_', strtolower($app->slug)) ?? 'app';
        $base = ltrim($base, '0123456789_');
        if ($base === '') {
            $base = 'app';
        }

        try {
            [$dbName, $username, $password] = $this->createPair($app, $engine, substr($base, 0, 26).'_db', substr($base, 0, 24).'_user', $by, $enforcePlan);
        } catch (ValidationException $e) {
            if (array_intersect(['name', 'username'], array_keys($e->errors())) === []) {
                throw $e;
            }

            // The name can be taken by something the panel doesn't know of (the customer's own
            // database, or a login left by a failed attempt), which must not block every deploy.
            $base = substr($base, 0, 20).'_'.Str::lower(Str::random(4));
            [$dbName, $username, $password] = $this->createPair($app, $engine, "{$base}_db", "{$base}_user", $by, $enforcePlan);
        }

        return $this->attach($app, $type, $engine, $dbName, $username, $password);
    }

    /**
     * @return array{string, string, string} database, username, password
     *
     * @throws ValidationException
     */
    private function createPair(Application $app, DatabaseEngine $engine, string $dbName, string $username, ?User $by, bool $enforcePlan): array
    {
        $server = $app->server;
        $dbName = $this->uniqueDbName($server->id, $engine, $dbName);
        $username = $this->uniqueUsername($server->id, $engine, $username);
        $db = $this->createDatabase->handle($server, $dbName, $engine, $by, $enforcePlan, $app->id);

        try {
            [, $password] = $this->createUser->handle($server, $username, $engine, [$db->ulid], $by, $app->id);
        } catch (ValidationException $e) {
            // Brand new and empty. If this fails too, the row stays and goes when the app is deleted.
            rescue(fn () => $this->deleteDatabase->handle($db, $db->name, $by), report: false);

            throw $e;
        }

        return [$dbName, $username, $password];
    }

    /**
     * Fills in DB_* again from the database and user this app already owns.
     *
     * @return array{database: string, username: string, engine: string}|null
     */
    private function reattach(Application $app, AppType $type, DatabaseEngine $engine): ?array
    {
        $user = DatabaseUser::withoutTeamScope()
            ->where('server_id', $app->server_id)->where('application_id', $app->id)->where('engine', $engine)
            ->latest('id')->first();
        $db = $user?->databases()->withoutGlobalScopes()->where('database_instances.application_id', $app->id)->first();

        return $user !== null && $db !== null ? $this->attach($app, $type, $engine, $db->name, $user->username, $user->password) : null;
    }

    /** @return array{database: string, username: string, engine: string} */
    private function attach(Application $app, AppType $type, DatabaseEngine $engine, string $dbName, string $username, string $password): array
    {
        $defaults = $this->connectionDefaults($app, $type, $engine);
        $scheme = $engine === DatabaseEngine::MySql ? 'mysql' : 'postgresql';
        $databaseUrl = sprintf('%s://%s:%s@%s:%s/%s', $scheme, $username, rawurlencode($password), $defaults['DB_HOST'], $defaults['DB_PORT'], $dbName);

        $env = $app->production();
        foreach ([
            ...$defaults,
            'DB_DATABASE' => $dbName,
            'DB_USERNAME' => $username,
            'DB_PASSWORD' => $password,
            'DATABASE_URL' => $databaseUrl,
        ] as $key => $value) {
            $env->variables()->updateOrCreate(['key' => $key], ['value' => $value]);
        }

        return [
            'database' => $dbName,
            'username' => $username,
            'engine' => $engine->label(),
        ];
    }

    /** @return array{DB_CONNECTION: string, DB_HOST: string, DB_PORT: string} */
    private function connectionDefaults(Application $app, AppType $type, DatabaseEngine $engine): array
    {
        return [
            'DB_CONNECTION' => $engine === DatabaseEngine::MySql ? 'mysql' : 'pgsql',
            'DB_HOST' => $app->runsInDocker($type) ? 'host.docker.internal' : '127.0.0.1',
            'DB_PORT' => (string) $engine->port(),
        ];
    }

    /**
     * Whether the Environment has database settings that creating a database would overwrite.
     * A connection, host or port that's the same as what would be written doesn't count.
     *
     * @param  array<string, string>  $existing
     */
    private function hasOwnSettings(Application $app, AppType $type, DatabaseEngine $engine, array $existing): bool
    {
        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DATABASE_URL', 'DB_URL'] as $key) {
            if (($existing[$key] ?? '') !== '') {
                return true;
            }
        }

        foreach ($this->connectionDefaults($app, $type, $engine) as $key => $default) {
            $value = $existing[$key] ?? '';
            if ($value !== '' && $value !== $default && ! ($key === 'DB_HOST' && $value === 'localhost')) {
                return true;
            }
        }

        return false;
    }

    private function ownsDatabase(Application $app, string $name): bool
    {
        return DatabaseInstance::withoutTeamScope()->where('application_id', $app->id)->where('name', $name)->exists();
    }

    /** @throws ValidationException */
    private function ensurePostgres(Server $server, ?User $by, ?callable $output): void
    {
        // Another app's deploy may have installed it since this one loaded the server.
        if ($server->postgres_installed_at !== null || $server->refresh()->postgres_installed_at !== null) {
            return;
        }

        $output && $output("Installing PostgreSQL on {$server->name}. This takes a few minutes, once per server.\n");

        if (! $this->installPostgres->handle($server, $by)) {
            throw ValidationException::withMessages(['engine' => "PostgreSQL couldn't be installed on {$server->name}. See \"Install PostgreSQL\" in the server's activity log."]);
        }
    }

    /**
     * @param  list<string>  $files
     * @param  array<string, mixed>|null  $package
     */
    private function detectEngineForGitApp(
        Application $app,
        AppType $type,
        array $files,
        ?array $package,
        string $envExample,
    ): ?DatabaseEngine {
        $pgInstalled = $app->server->postgres_installed_at !== null;

        if ($envExample !== '') {
            if (preg_match('/^DB_CONNECTION\s*=\s*pgsql/mi', $envExample) === 1
                || preg_match('/^DATABASE_URL\s*=.*postgres/mi', $envExample) === 1) {
                return $pgInstalled ? DatabaseEngine::PostgreSql : DatabaseEngine::MySql;
            }
            if (preg_match('/^(DB_CONNECTION|DB_HOST|DB_DATABASE|DATABASE_URL)\s*=/mi', $envExample) === 1) {
                return DatabaseEngine::MySql;
            }
        }

        if ($type === AppType::Laravel) {
            return DatabaseEngine::MySql;
        }

        $deps = [
            ...array_keys(is_array($package['dependencies'] ?? null) ? $package['dependencies'] : []),
            ...array_keys(is_array($package['devDependencies'] ?? null) ? $package['devDependencies'] : []),
        ];

        $pgPackages = ['pg', 'postgres', 'postgresql'];
        $dbPackages = ['prisma', '@prisma/client', 'drizzle-orm', 'mysql2', 'mysql', 'typeorm', 'sequelize', 'knex'];

        if (array_intersect($pgPackages, $deps) !== []) {
            return $pgInstalled ? DatabaseEngine::PostgreSql : DatabaseEngine::MySql;
        }

        if (array_intersect($dbPackages, $deps) !== [] || in_array('prisma/schema.prisma', $files, true)) {
            return DatabaseEngine::MySql;
        }

        return null;
    }

    private function uniqueDbName(int $serverId, DatabaseEngine $engine, string $candidate): string
    {
        $name = $candidate;
        $i = 1;
        while (DatabaseInstance::withoutTeamScope()->where('server_id', $serverId)->where('engine', $engine)->where('name', $name)->exists()) {
            $name = substr($candidate, 0, 28)."_{$i}";
            $i++;
        }

        return $name;
    }

    private function uniqueUsername(int $serverId, DatabaseEngine $engine, string $candidate): string
    {
        $name = $candidate;
        $i = 1;
        while (DatabaseUser::withoutTeamScope()->where('server_id', $serverId)->where('engine', $engine)->where('username', $name)->exists()) {
            $name = substr($candidate, 0, 28)."_{$i}";
            $i++;
        }

        return $name;
    }
}

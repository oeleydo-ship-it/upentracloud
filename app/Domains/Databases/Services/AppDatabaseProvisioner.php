<?php

declare(strict_types=1);

namespace App\Domains\Databases\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Actions\CreateDatabase;
use App\Domains\Databases\Actions\CreateDatabaseUser;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Marketplace\Models\Template;
use App\Models\User;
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
     * Detects whether a Git app requires a database and automatically creates one + a user
     * on the app's server if not already configured in the app's Environment.
     *
     * @param  list<string>  $files
     * @param  array<string, mixed>|null  $package
     * @return array{database: string, username: string, engine: string}|null
     */
    public function provisionForGitApp(
        Application $app,
        AppType $type,
        array $files = [],
        ?array $package = null,
        string $envExample = '',
        ?User $by = null,
    ): ?array {
        $env = $app->production();
        $existing = $env->variables()->pluck('value', 'key')->all();

        if (isset($existing['DB_DATABASE']) && $existing['DB_DATABASE'] !== '') {
            return null;
        }
        if (isset($existing['DATABASE_URL']) && $existing['DATABASE_URL'] !== '') {
            return null;
        }

        $engine = $this->detectEngineForGitApp($app, $type, $files, $package, $envExample);
        if ($engine === null) {
            return null;
        }

        // Deploy-time provisioning: a deploy never fails on the database quota (it still counts).
        return $this->createAndAttach($app, $type, $engine, $by, enforcePlan: false);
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
        $server = $app->server;
        $base = preg_replace('/[^a-z0-9_]/', '_', strtolower($app->slug)) ?? 'app';
        $base = ltrim($base, '0123456789_');
        if ($base === '') {
            $base = 'app';
        }

        $dbName = $this->uniqueDbName($server->id, $engine, substr($base, 0, 26).'_db');
        $username = $this->uniqueUsername($server->id, $engine, substr($base, 0, 24).'_user');

        $db = $this->createDatabase->handle($server, $dbName, $engine, $by, $enforcePlan, $app->id);
        [, $password] = $this->createUser->handle($server, $username, $engine, [$db->ulid], $by, $app->id);

        $host = $app->runsInDocker($type) ? 'host.docker.internal' : '127.0.0.1';
        $port = $engine->port();
        $connection = $engine === DatabaseEngine::MySql ? 'mysql' : 'pgsql';
        $scheme = $engine === DatabaseEngine::MySql ? 'mysql' : 'postgresql';
        $databaseUrl = sprintf('%s://%s:%s@%s:%d/%s', $scheme, $username, rawurlencode($password), $host, $port, $dbName);

        $env = $app->production();
        foreach ([
            'DB_CONNECTION' => $connection,
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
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

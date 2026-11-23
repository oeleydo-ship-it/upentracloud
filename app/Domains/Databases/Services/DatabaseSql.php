<?php

declare(strict_types=1);

namespace App\Domains\Databases\Services;

use App\Domains\Databases\Enums\DatabaseEngine;

/**
 * Builds the SQL for each database change. Names have already passed DatabaseNames
 * (lowercase letters, digits and underscores) and passwords are letters and digits,
 * so nothing can break out of the quoting; identifiers are still quoted.
 *
 * Every builder returns chunks: SQL plus the database to connect to (PostgreSQL
 * needs a connection per database for schema grants; MySQL ignores it). All
 * statements are idempotent, so a re-run after a partial failure converges.
 *
 * @phpstan-type Chunk array{database: string|null, sql: string}
 */
final class DatabaseSql
{
    /** @return list<Chunk> */
    public static function createDatabase(DatabaseEngine $engine, string $name): array
    {
        return match ($engine) {
            DatabaseEngine::MySql => [self::chunk("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;")],
            DatabaseEngine::PostgreSql => [self::chunk(
                "SELECT 'CREATE DATABASE \"{$name}\" OWNER postgres' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '{$name}')\\gexec",
                // Only users granted access may connect (PostgreSQL lets everyone connect by default).
                "REVOKE ALL ON DATABASE \"{$name}\" FROM PUBLIC;",
            )],
        };
    }

    /** @return list<Chunk> */
    public static function dropDatabase(DatabaseEngine $engine, string $name): array
    {
        return match ($engine) {
            DatabaseEngine::MySql => [self::chunk("DROP DATABASE IF EXISTS `{$name}`;")],
            DatabaseEngine::PostgreSql => [self::chunk("DROP DATABASE IF EXISTS \"{$name}\" WITH (FORCE);")],
        };
    }

    /**
     * @param  list<string>  $granted  databases the user may use
     * @param  list<string>  $all  every database of this engine on the server
     * @return list<Chunk>
     */
    public static function createUser(DatabaseEngine $engine, string $username, string $password, array $granted, array $all): array
    {
        $create = match ($engine) {
            DatabaseEngine::MySql => [self::chunk(
                "CREATE USER IF NOT EXISTS '{$username}'@'%' IDENTIFIED BY '{$password}';",
                // A leftover user from an earlier failed attempt gets this password too.
                "ALTER USER '{$username}'@'%' IDENTIFIED BY '{$password}';",
            )],
            DatabaseEngine::PostgreSql => [self::chunk(
                'DO $$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = \''.$username.'\') THEN '
                    .'CREATE ROLE "'.$username.'" LOGIN PASSWORD \''.$password.'\'; END IF; END $$;',
                "ALTER ROLE \"{$username}\" LOGIN PASSWORD '{$password}';",
            )],
        };

        return [...$create, ...self::grants($engine, $username, $granted, $all)];
    }

    /** @return list<Chunk> */
    public static function setPassword(DatabaseEngine $engine, string $username, string $password): array
    {
        return match ($engine) {
            DatabaseEngine::MySql => [self::chunk("ALTER USER '{$username}'@'%' IDENTIFIED BY '{$password}';")],
            DatabaseEngine::PostgreSql => [self::chunk("ALTER ROLE \"{$username}\" LOGIN PASSWORD '{$password}';")],
        };
    }

    /**
     * Re-renders the user's access in full: everything is revoked except the granted databases.
     *
     * @param  list<string>  $granted
     * @param  list<string>  $all
     * @return list<Chunk>
     */
    public static function grants(DatabaseEngine $engine, string $username, array $granted, array $all): array
    {
        if ($engine === DatabaseEngine::MySql) {
            return [self::chunk(...[
                "REVOKE ALL PRIVILEGES, GRANT OPTION FROM '{$username}'@'%';",
                ...array_map(fn (string $db) => "GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$username}'@'%';", $granted),
                'FLUSH PRIVILEGES;',
            ])];
        }

        $chunks = [];
        foreach ($all as $db) {
            $chunks[] = in_array($db, $granted, true)
                ? self::chunk("GRANT ALL PRIVILEGES ON DATABASE \"{$db}\" TO \"{$username}\";")
                : self::chunk("REVOKE ALL PRIVILEGES ON DATABASE \"{$db}\" FROM \"{$username}\";");
            $chunks[] = in_array($db, $granted, true)
                ? self::in($db, "GRANT ALL ON SCHEMA public TO \"{$username}\";")
                : self::in($db, "REVOKE ALL ON SCHEMA public FROM \"{$username}\";");
        }

        return $chunks;
    }

    /**
     * @param  list<string>  $all  every database of this engine on the server
     * @return list<Chunk>
     */
    public static function dropUser(DatabaseEngine $engine, string $username, array $all): array
    {
        if ($engine === DatabaseEngine::MySql) {
            return [self::chunk("DROP USER IF EXISTS '{$username}'@'%';")];
        }

        // A role can't be dropped while it owns objects or holds privileges in any database.
        $chunks = array_map(fn (string $db) => self::in(
            $db,
            'DO $$ BEGIN IF EXISTS (SELECT FROM pg_roles WHERE rolname = \''.$username.'\') THEN '
                .'REASSIGN OWNED BY "'.$username.'" TO postgres; DROP OWNED BY "'.$username.'"; END IF; END $$;',
        ), $all);

        return [...$chunks, self::chunk("DROP ROLE IF EXISTS \"{$username}\";")];
    }

    /** @return Chunk */
    private static function chunk(string ...$statements): array
    {
        return ['database' => null, 'sql' => implode("\n", $statements)];
    }

    /**
     * SQL run while connected to $database.
     *
     * @return Chunk
     */
    private static function in(string $database, string ...$statements): array
    {
        return ['database' => $database, 'sql' => implode("\n", $statements)];
    }
}

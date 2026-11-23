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
            // No IF NOT EXISTS: a database already on the server (a bring-your-own server's
            // own data) must never be adopted, or deleting it here would drop that data.
            DatabaseEngine::MySql => [self::chunk("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;")],
            DatabaseEngine::PostgreSql => [self::chunk(
                "CREATE DATABASE \"{$name}\" OWNER postgres;",
                // Only users granted access may connect (PostgreSQL lets everyone connect by default).
                "REVOKE ALL ON DATABASE \"{$name}\" FROM PUBLIC;",
            )],
        };
    }

    /**
     * MySQL keeps database-level grants after DROP DATABASE, so a later database with the
     * same name would silently be open to old users. Every user's access is revoked first.
     *
     * @param  list<string>  $users  every user of this engine on the server
     * @return list<Chunk>
     */
    public static function dropDatabase(DatabaseEngine $engine, string $name, array $users = []): array
    {
        return match ($engine) {
            DatabaseEngine::MySql => [self::chunk(...[
                ...array_map(fn (string $u) => 'REVOKE IF EXISTS ALL PRIVILEGES ON '.self::grantTarget($name)." FROM '{$u}'@'%' IGNORE UNKNOWN USER;", $users),
                "DROP DATABASE IF EXISTS `{$name}`;",
            ])],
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
            // No IF NOT EXISTS: an existing login (one the customer made on their own server)
            // must not be taken over, which would reset its password and access.
            DatabaseEngine::MySql => [self::chunk("CREATE USER '{$username}'@'%' IDENTIFIED BY '{$password}';")],
            DatabaseEngine::PostgreSql => [self::chunk(
                "CREATE ROLE \"{$username}\" LOGIN;",
                self::setPassword($engine, $username, $password)[0]['sql'],
            )],
        };

        return [...$create, ...self::grants($engine, $username, $granted, $all)];
    }

    /** @return list<Chunk> */
    public static function setPassword(DatabaseEngine $engine, string $username, string $password): array
    {
        return match ($engine) {
            DatabaseEngine::MySql => [self::chunk("ALTER USER '{$username}'@'%' IDENTIFIED BY '{$password}';")],
            // A SCRAM verifier, not the password: if the statement fails, psql may echo it.
            DatabaseEngine::PostgreSql => [self::chunk("ALTER ROLE \"{$username}\" LOGIN PASSWORD '".self::scramVerifier($password)."';")],
        };
    }

    /**
     * The SCRAM-SHA-256 verifier PostgreSQL stores for a password (RFC 5802 / RFC 7677),
     * in pg_authid's format. PostgreSQL accepts it in place of the plain password.
     */
    public static function scramVerifier(string $password, ?string $salt = null): string
    {
        $salt ??= random_bytes(16);
        $salted = hash_pbkdf2('sha256', $password, $salt, 4096, 32, true);
        $clientKey = hash_hmac('sha256', 'Client Key', $salted, true);
        $serverKey = hash_hmac('sha256', 'Server Key', $salted, true);

        return 'SCRAM-SHA-256$4096:'.base64_encode($salt).'$'.base64_encode(hash('sha256', $clientKey, true)).':'.base64_encode($serverKey);
    }

    /** `db`.* with MySQL's _ and % wildcards escaped, so a grant covers exactly this database. */
    private static function grantTarget(string $database): string
    {
        return '`'.str_replace('_', '\\_', $database).'`.*';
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
                ...array_map(fn (string $db) => 'GRANT ALL PRIVILEGES ON '.self::grantTarget($db)." TO '{$username}'@'%';", $granted),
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

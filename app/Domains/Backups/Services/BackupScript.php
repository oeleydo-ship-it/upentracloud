<?php

declare(strict_types=1);

namespace App\Domains\Backups\Services;

use App\Domains\Backups\Models\Backup;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Shared\Support\Shell;
use InvalidArgumentException;

/**
 * Bash run on the server (as root, via SshService::runScript, which deletes the script
 * afterwards). Secrets go into 0600 files inside a 0700 work dir that a trap removes;
 * they never appear on a command line. Output lines starting with UPENTRA_ are parsed
 * by the panel.
 */
final class BackupScript
{
    public const FILE_PATHS = ['etc/nginx', 'etc/supervisor', 'home/upentra/apps'];

    public const RESTORE_DIR = '/var/backups/upentra/restores';

    public static function backup(Backup $backup, string $objectKey): string
    {
        $produce = $backup->kind === 'files'
            ? self::filesArchive()
            : self::dump($backup).' | gzip -6 > "$ARCHIVE"';

        $encrypt = $backup->encrypted ? <<<'BASH'
            openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -in "$ARCHIVE" -out "$WORK/archive.enc" -pass "file:$WORK/key"
            UPLOAD="$WORK/archive.enc"
            BASH : 'UPLOAD="$ARCHIVE"';

        $url = Shell::quote(S3Location::for($backup->destination)->objectUrl($objectKey));

        return implode("\n", [
            self::prelude($backup),
            'ARCHIVE="$WORK/archive.gz"',
            $produce,
            'gzip -t "$ARCHIVE"',
            $encrypt,
            'SIZE=$(stat -c%s "$UPLOAD")',
            'if [ "$SIZE" -gt 5000000000 ]; then echo "UPENTRA_ERROR archive is larger than 5 GB, which a single upload cannot store"; exit 4; fi',
            'SHA=$(sha256sum "$UPLOAD" | cut -d" " -f1)',
            'MD5=$(md5sum "$UPLOAD" | cut -d" " -f1)',
            "curl -fsS --retry 3 -K \"\$WORK/curl.cfg\" -H 'x-amz-content-sha256: UNSIGNED-PAYLOAD' -T \"\$UPLOAD\" -o /dev/null {$url}",
            'echo "UPENTRA_BACKUP size=$SIZE sha256=$SHA md5=$MD5"',
            '',
        ]);
    }

    public static function restore(Backup $backup): string
    {
        if ($backup->storage_path === null || $backup->checksum_sha256 === null) {
            throw new InvalidArgumentException('Only verified backups can be restored.');
        }

        $url = Shell::quote(S3Location::for($backup->destination)->objectUrl($backup->storage_path));
        $decrypt = $backup->encrypted
            ? 'openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in "$WORK/download" -out "$WORK/archive.gz" -pass "file:$WORK/key"'
            : 'mv "$WORK/download" "$WORK/archive.gz"';

        if ($backup->kind === 'files') {
            $target = Shell::quote(self::RESTORE_DIR.'/'.$backup->ulid);
            $apply = implode("\n", [
                "rm -rf {$target} && mkdir -p {$target}",
                "tar -xzf \"\$WORK/archive.gz\" -C {$target}",
                // The ULID is [0-9A-Z] only, so the path needs no quoting in the echo.
                'echo "UPENTRA_RESTORE files='.self::RESTORE_DIR.'/'.$backup->ulid.'"',
            ]);
        } else {
            $apply = implode("\n", [
                'gunzip -c "$WORK/archive.gz" | '.self::import($backup),
                ...self::giveTablesBack($backup),
                'echo "UPENTRA_RESTORE database=ok"',
            ]);
        }

        return implode("\n", [
            self::prelude($backup),
            "curl -fsS --retry 3 -K \"\$WORK/curl.cfg\" -H 'x-amz-content-sha256: UNSIGNED-PAYLOAD' -o \"\$WORK/download\" {$url}",
            'GOT=$(sha256sum "$WORK/download" | cut -d" " -f1)',
            'if [ "$GOT" != '.Shell::quote($backup->checksum_sha256).' ]; then echo "UPENTRA_ERROR checksum mismatch: the downloaded archive is not the one that was verified"; exit 3; fi',
            $decrypt,
            'gzip -t "$WORK/archive.gz"',
            $apply,
            '',
        ]);
    }

    /** Strict mode, a private work dir, the curl config and (for encrypted backups) the key file. */
    private static function prelude(Backup $backup): string
    {
        $destination = $backup->destination;
        $location = S3Location::for($destination);
        $credentials = $destination->credentials;
        $user = self::curlString(($credentials['access_key'] ?? '').':'.($credentials['secret_key'] ?? ''));
        $sigv4 = self::curlString("aws:amz:{$location->region}:s3");

        $lines = [
            'set -euo pipefail',
            'umask 077',
            'mkdir -p /var/backups/upentra',
            'WORK=$(mktemp -d /var/backups/upentra/run.XXXXXXXX)',
            "trap 'rm -rf \"\$WORK\"' EXIT",
            "cat > \"\$WORK/curl.cfg\" <<'UPENTRA_CURL_CONFIG'",
            "user = {$user}",
            "aws-sigv4 = {$sigv4}",
            'UPENTRA_CURL_CONFIG',
        ];

        if ($backup->encrypted) {
            $lines[] = "cat > \"\$WORK/key\" <<'UPENTRA_KEY'";
            $lines[] = $destination->encryptionKey();
            $lines[] = 'UPENTRA_KEY';
        }

        return implode("\n", $lines);
    }

    private static function filesArchive(): string
    {
        $paths = implode(' ', self::FILE_PATHS);

        return implode("\n", [
            'PATHS=()',
            "for p in {$paths}; do [ -e \"/\$p\" ] && PATHS+=(\"\$p\"); done",
            'if [ ${#PATHS[@]} -eq 0 ]; then echo "UPENTRA_ERROR nothing to back up"; exit 4; fi',
            // tar exits 1 when a file changed while it was read; that still gives a usable archive.
            'tar -czf "$ARCHIVE" --exclude="*/node_modules" -C / "${PATHS[@]}" || [ $? -eq 1 ]',
        ]);
    }

    private static function dump(Backup $backup): string
    {
        $database = $backup->database ?? throw new InvalidArgumentException('A database backup needs its database.');
        $name = self::databaseName($database->name);

        return $database->engine === DatabaseEngine::MySql
            ? "mysqldump --protocol=socket -u root --single-transaction --quick --routines --triggers {$name}"
            : "sudo -u postgres pg_dump --clean --if-exists --no-owner {$name}";
    }

    private static function import(Backup $backup): string
    {
        $database = $backup->database ?? throw new InvalidArgumentException('A database restore needs its database.');
        $name = self::databaseName($database->name);

        return $database->engine === DatabaseEngine::MySql
            ? "mysql --protocol=socket -u root {$name}"
            : "sudo -u postgres psql -v ON_ERROR_STOP=1 --quiet {$name}";
    }

    /**
     * PostgreSQL dumps carry no owners, so an import leaves every table with the postgres superuser
     * and the app would get "permission denied". Hands them to the database's own user: the app's,
     * or the only one with access. Sequences and indexes of a table follow it.
     *
     * @return list<string>
     */
    private static function giveTablesBack(Backup $backup): array
    {
        $database = $backup->database;
        if ($database === null || $database->engine !== DatabaseEngine::PostgreSql) {
            return [];
        }

        $users = $database->users()->withoutGlobalScopes()->get();
        $owner = $users->first(fn (DatabaseUser $u) => $u->application_id !== null && $u->application_id === $database->application_id)
            ?? ($users->count() === 1 ? $users->first() : null);
        if ($owner === null || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $owner->username) !== 1) {
            return [];
        }

        return [
            'sudo -u postgres psql -v ON_ERROR_STOP=1 -X --quiet '.self::databaseName($database->name)." <<'UPENTRA_SQL'",
            'DO $$ DECLARE item record; BEGIN',
            '  FOR item IN SELECT c.oid::regclass AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace',
            "    WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S') AND c.relowner = 'postgres'::regrole",
            "      AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'",
            // Not what an extension owns, nor a sequence that belongs to a column.
            "      AND NOT EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('e', 'a', 'i'))",
            "  LOOP EXECUTE format('ALTER TABLE %s OWNER TO %I', item.name, '{$owner->username}'); END LOOP;",
            'END $$;',
            'UPENTRA_SQL',
        ];
    }

    private static function databaseName(string $name): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid database name {$name}.");
        }

        return $name;
    }

    /** A double-quoted curl config value. */
    private static function curlString(string $value): string
    {
        return '"'.str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value).'"';
    }
}

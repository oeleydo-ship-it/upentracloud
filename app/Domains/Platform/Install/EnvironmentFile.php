<?php

declare(strict_types=1);

namespace App\Domains\Platform\Install;

use RuntimeException;

/**
 * Writes the first .env for a shared-hosting install. Never overwrites an existing
 * file: it is opened with mode `x`, which fails when the file exists.
 */
final class EnvironmentFile
{
    public function __construct(private readonly string $path) {}

    public static function forApp(): self
    {
        return new self(app()->environmentFilePath());
    }

    public function exists(): bool
    {
        return file_exists($this->path);
    }

    /**
     * @param  array{driver: string, host: string, port: int, database: string, username: string, password: string}  $db
     */
    public function write(array $db, string $appKey, string $appUrl): void
    {
        $values = [
            'APP_NAME' => 'Upentra',
            'APP_ENV' => 'production',
            'APP_KEY' => $appKey,
            'APP_DEBUG' => 'false',
            'APP_URL' => rtrim($appUrl, '/'),
            '',
            'LOG_CHANNEL' => 'daily',
            'LOG_LEVEL' => 'warning',
            '',
            'DB_CONNECTION' => $db['driver'],
            'DB_HOST' => $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $db['password'],
            '',
            '# Shared hosting: no Redis or long-running processes. See docs/install/cpanel.md.',
            'SESSION_DRIVER' => 'file',
            'SESSION_ENCRYPT' => 'true',
            // Over plain HTTP a secure-only cookie would never come back, so sign-in would fail.
            'SESSION_SECURE_COOKIE' => str_starts_with($appUrl, 'https://') ? 'true' : 'false',
            'CACHE_STORE' => 'file',
            'QUEUE_CONNECTION' => 'database',
            'BROADCAST_CONNECTION' => 'log',
            'FILESYSTEM_DISK' => 'local',
            'MAIL_MAILER' => 'log',
        ];

        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = is_int($key) ? $value : $key.'='.self::quote($value);
        }

        $handle = @fopen($this->path, 'x');

        if ($handle === false) {
            throw new RuntimeException('Could not create .env (it already exists or the folder is not writable).');
        }

        fwrite($handle, implode("\n", $lines)."\n");
        fclose($handle);
        @chmod($this->path, 0600);
    }

    /** Double-quoted, with the characters dotenv treats specially escaped. */
    public static function quote(string $value): string
    {
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new RuntimeException('Environment values cannot contain line breaks.');
        }

        return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }
}

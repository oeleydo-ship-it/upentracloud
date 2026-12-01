<?php

declare(strict_types=1);

namespace App\Domains\Platform\Install;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/** Where the installer's database stands: reachable, migrated, ready. */
class DatabaseStatus
{
    public const UNREACHABLE = 'unreachable';

    public const UNMIGRATED = 'unmigrated';

    public const READY = 'ready';

    public function __construct(private readonly Migrator $migrator) {}

    /** @return array{status: string, error: string|null, pending: int} */
    public function check(): array
    {
        try {
            DB::connection()->getPdo();
            $pending = $this->pendingMigrations();
        } catch (Throwable $e) {
            return ['status' => self::UNREACHABLE, 'error' => self::safeMessage($e), 'pending' => 0];
        }

        return ['status' => $pending > 0 ? self::UNMIGRATED : self::READY, 'error' => null, 'pending' => $pending];
    }

    /**
     * Tries credentials typed into the installer without touching the app's connections.
     *
     * @param  array{driver: string, host: string, port: int, database: string, username: string, password: string}  $db
     */
    public static function probe(array $db): ?string
    {
        $dsn = sprintf(
            '%s:host=%s;port=%d;dbname=%s',
            $db['driver'] === 'pgsql' ? 'pgsql' : 'mysql',
            $db['host'],
            $db['port'],
            $db['database'],
        );

        try {
            new PDO($dsn, $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        } catch (Throwable $e) {
            return self::safeMessage($e);
        }

        return null;
    }

    private function pendingMigrations(): int
    {
        if (! $this->migrator->repositoryExists()) {
            return count($this->migrationFiles()) ?: 1;
        }

        return count(array_diff(array_keys($this->migrationFiles()), $this->migrator->getRepository()->getRan()));
    }

    /** @return array<string, string> */
    private function migrationFiles(): array
    {
        return $this->migrator->getMigrationFiles(array_merge([database_path('migrations')], $this->migrator->paths()));
    }

    /** Driver errors can echo connection details back; keep the useful part only. */
    private static function safeMessage(Throwable $e): string
    {
        $message = preg_replace('/\s*\(Connection: .*$/s', '', $e->getMessage()) ?? $e->getMessage();

        return mb_strimwidth(trim($message), 0, 300, '…');
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Provisioning\TaskRunner;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Enums\ServerTaskStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Inventories installed PHP binaries, PHP-FPM services, and extensions on managed servers,
 * and installs specific PHP versions on demand.
 */
final class PhpVersionManager
{
    public const DEFAULT_VERSION = '8.4';

    /** @var list<string> */
    public const SUPPORTED = ['8.1', '8.2', '8.3', '8.4'];

    /** Exit codes of servers.ensure-php-pgsql. */
    public const PHP_MISSING_EXIT = 89;

    public const PGSQL_MISSING_EXIT = 90;

    /** @var list<string> */
    public const REQUIRED_LARAVEL_EXTENSIONS = [
        'bcmath',
        'ctype',
        'curl',
        'dom',
        'fileinfo',
        'mbstring',
        'openssl',
        'pdo',
        'tokenizer',
        'xml',
    ];

    public function __construct(
        private readonly SshService $ssh,
        private readonly ScriptRenderer $scripts,
        private readonly TaskRunner $tasks,
        private readonly AuditLogger $audit,
    ) {}

    public static function normalize(?string $version): string
    {
        $v = trim((string) $version);

        if ($v === '') {
            return self::DEFAULT_VERSION;
        }

        if (! in_array($v, self::SUPPORTED, true)) {
            throw new InvalidArgumentException("Unsupported PHP version: {$v}.");
        }

        return $v;
    }

    public static function binaryFor(?string $version): string
    {
        return 'php'.self::normalize($version);
    }

    public static function fpmServiceFor(?string $version): string
    {
        return 'php'.self::normalize($version).'-fpm';
    }

    /** @return array<int, string> servers.ensure-php-pgsql exit code => what to tell the user */
    public static function pgsqlFailures(Server $server, string $version): array
    {
        return [
            self::PHP_MISSING_EXIT => "PHP {$version} isn't installed on {$server->name}. Choose another PHP version in the app's Settings, then deploy again.",
            self::PGSQL_MISSING_EXIT => "The PostgreSQL extension for PHP {$version} couldn't be installed on {$server->name}. Run `apt-get install php{$version}-pgsql` there to see why, then deploy again.",
        ];
    }

    /**
     * Makes sure this PHP version can talk to PostgreSQL, installing its extension when missing.
     *
     * @throws RuntimeException with a message for the user
     * @throws SshException
     */
    public function ensurePgsql(Server $server, string $version): void
    {
        $result = $this->ssh->runScript($server, $this->scripts->render('servers.ensure-php-pgsql', ['version' => self::normalize($version)]), timeout: 300);

        if (! $result->successful()) {
            $failures = self::pgsqlFailures($server, $version);

            throw new RuntimeException($failures[$result->exitCode] ?? $failures[self::PGSQL_MISSING_EXIT]);
        }
    }

    public static function fpmSocketFor(?string $version): string
    {
        return '/run/php/'.self::fpmServiceFor($version).'.sock';
    }

    /**
     * Parses `::php::ver|full|service|fpm_installed|fpm_state|sock_exists|exts` lines.
     *
     * @return list<array{version: string, fullVersion: string, fpmService: string, fpmInstalled: bool, fpmStatus: string, socketReady: bool, extensions: list<string>, missingLaravelExtensions: list<string>}>
     */
    public static function parseInventory(string $output): array
    {
        $items = [];

        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (! str_starts_with($line, '::php::')) {
                continue;
            }

            $parts = explode('|', substr($line, 7), 7);
            if (count($parts) < 7) {
                continue;
            }

            [$ver, $full, $service, $fpmInstalled, $fpmState, $sockExists, $extRaw] = $parts;
            if (! in_array($ver, self::SUPPORTED, true)) {
                continue;
            }

            $extensions = array_values(array_filter(
                array_map(static fn (string $e): string => strtolower(trim($e)), explode(',', $extRaw)),
                static fn (string $e): bool => $e !== '',
            ));
            $missing = array_values(array_diff(self::REQUIRED_LARAVEL_EXTENSIONS, $extensions));

            $items[] = [
                'version' => $ver,
                'fullVersion' => trim($full),
                'fpmService' => trim($service),
                'fpmInstalled' => $fpmInstalled === '1',
                'fpmStatus' => trim($fpmState) !== '' ? trim($fpmState) : 'inactive',
                'socketReady' => $sockExists === '1',
                'extensions' => $extensions,
                'missingLaravelExtensions' => $missing,
            ];
        }

        usort($items, static fn (array $a, array $b): int => version_compare($a['version'], $b['version']));

        return $items;
    }

    /**
     * Inspects installed PHP versions, FPM services, and extensions on the server and stores them.
     *
     * @return list<array{version: string, fullVersion: string, fpmService: string, fpmInstalled: bool, fpmStatus: string, socketReady: bool, extensions: list<string>, missingLaravelExtensions: list<string>}>
     *
     * @throws ValidationException
     */
    public function inventory(Server $server): array
    {
        if ($server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['server' => "Server {$server->name} must be ready before inspecting PHP versions."]);
        }

        $script = $this->scripts->render('servers.inventory-php', []);

        try {
            $result = $this->ssh->runScript($server, $script, timeout: 60);
        } catch (SshException $e) {
            throw ValidationException::withMessages(['server' => $e->getMessage()]);
        }

        $inventory = self::parseInventory($result->output);

        $server->forceFill([
            'php_inventory' => $inventory,
            'php_inventory_at' => now(),
        ])->save();

        return $inventory;
    }

    /**
     * Installs a specific PHP version + FPM + Laravel extensions on the server, then refreshes inventory.
     *
     * @return list<array{version: string, fullVersion: string, fpmService: string, fpmInstalled: bool, fpmStatus: string, socketReady: bool, extensions: list<string>, missingLaravelExtensions: list<string>}>
     *
     * @throws ValidationException
     */
    public function install(Server $server, string $version, ?User $by = null): array
    {
        if (! in_array($version, self::SUPPORTED, true)) {
            throw ValidationException::withMessages(['version' => 'Choose a supported PHP version (8.1, 8.2, 8.3, or 8.4).']);
        }

        if ($server->status !== ServerStatus::Ready) {
            throw ValidationException::withMessages(['server' => "Server {$server->name} must be ready before installing PHP {$version}."]);
        }

        $script = $this->scripts->render('servers.install-php', ['version' => $version]);

        try {
            $task = $this->tasks->run($server, "Install PHP {$version} & FPM", $script, $by, 600);
        } catch (SshException $e) {
            throw ValidationException::withMessages(['server' => $e->getMessage()]);
        }

        if ($task->status !== ServerTaskStatus::Finished) {
            throw ValidationException::withMessages(['server' => "Installing PHP {$version} failed on {$server->name}. Check the task log."]);
        }

        $this->audit->record('server.php_installed', $server, ['version' => $version]);

        return $this->inventory($server);
    }
}

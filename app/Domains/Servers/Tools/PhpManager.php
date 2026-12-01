<?php

declare(strict_types=1);

namespace App\Domains\Servers\Tools;

use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;

/**
 * PHP 8.4 (the version Upentra provisions): effective FPM settings, loaded extensions,
 * a validated settings override and extension installs from an allowlist.
 */
final class PhpManager
{
    public const VERSION = '8.4';

    public const OVERRIDE = '99-upentra.ini';

    /** setting => validation pattern for the value */
    public const SETTINGS = [
        'memory_limit' => '/^(-1|\d{2,5}M|[1-8]G)$/',
        'upload_max_filesize' => '/^(\d{1,5}M|[1-8]G)$/',
        'post_max_size' => '/^(\d{1,5}M|[1-8]G)$/',
        'max_execution_time' => '/^\d{1,4}$/',
        'max_input_time' => '/^(-1|\d{1,4})$/',
        'max_input_vars' => '/^\d{3,6}$/',
    ];

    public const EXTENSIONS = [
        'bcmath', 'curl', 'gd', 'gmp', 'igbinary', 'imagick', 'imap', 'intl', 'ldap', 'mbstring', 'memcached',
        'mongodb', 'msgpack', 'mysql', 'pgsql', 'redis', 'soap', 'sqlite3', 'xml', 'zip',
    ];

    public function __construct(private readonly SshService $ssh) {}

    /**
     * @return array{installed: bool, version: string|null, extensions: list<string>, settings: array<string, string>, override: array<string, string>}
     *
     * @throws SshException
     */
    public function inspect(Server $server): array
    {
        $v = self::VERSION;
        $keys = implode(',', array_map(fn ($k) => "'{$k}'", array_keys(self::SETTINGS)));
        // Read FPM's ini files the way FPM does (php.ini, then conf.d in order): the CLI forces some
        // values at runtime (max_execution_time = 0), so ini_get/get_cfg_var would misreport them.
        $php = "\$v = []; foreach (array_merge(['/etc/php/{$v}/fpm/php.ini'], glob('/etc/php/{$v}/fpm/conf.d/*.ini') ?: []) as \$f) { \$a = @parse_ini_file(\$f, false, INI_SCANNER_RAW); if (is_array(\$a)) { \$v = array_merge(\$v, \$a); } } "
            ."foreach ([{$keys}] as \$k) { echo 'INI:', \$k, '=', \$v[\$k] ?? ini_get(\$k), PHP_EOL; }";

        $script = implode("\n", [
            "if ! command -v php{$v} >/dev/null 2>&1; then echo 'PHP_MISSING'; exit 0; fi",
            "echo \"VERSION:\$(php{$v} -r 'echo PHP_VERSION;')\"",
            "php{$v} -m 2>/dev/null | grep -v '^\\[' | grep -v '^\$' | sed 's/^/EXT:/'",
            "PHP_INI_SCAN_DIR=/etc/php/{$v}/fpm/conf.d php{$v} -c /etc/php/{$v}/fpm/php.ini -r ".Shell::quote($php),
            "cat /etc/php/{$v}/fpm/conf.d/".self::OVERRIDE." 2>/dev/null | sed 's/^/OVR:/'",
        ]);

        $out = $this->ssh->execute($server, $script, timeout: 30)->output;

        if (str_contains($out, 'PHP_MISSING')) {
            return ['installed' => false, 'version' => null, 'extensions' => [], 'settings' => [], 'override' => []];
        }

        $version = null;
        $extensions = [];
        $settings = [];
        $override = [];
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            if (str_starts_with($line, 'VERSION:')) {
                $version = trim(substr($line, 8));
            } elseif (str_starts_with($line, 'EXT:')) {
                $extensions[] = strtolower(trim(substr($line, 4)));
            } elseif (preg_match('/^INI:([a-z_.]+)=(.*)$/', $line, $m) === 1) {
                $settings[$m[1]] = trim($m[2]);
            } elseif (preg_match('/^OVR:([a-z_.]+)\s*=\s*(.*)$/', $line, $m) === 1) {
                $override[$m[1]] = trim($m[2], " \"'");
            }
        }

        sort($extensions);

        return ['installed' => true, 'version' => $version, 'extensions' => array_values(array_unique($extensions)), 'settings' => $settings, 'override' => $override];
    }

    /** @param  array<string, string>  $values */
    public static function overrideFile(array $values): string
    {
        $lines = ['; Managed by Upentra (server tools). Changes here are overwritten from the panel.'];
        foreach (self::SETTINGS as $key => $pattern) {
            if (isset($values[$key]) && preg_match($pattern, $values[$key]) === 1) {
                $lines[] = "{$key} = {$values[$key]}";
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Writes the override for FPM and CLI, checks the FPM config and reloads it. When the
     * check fails, the previous files come back.
     *
     * @param  array<string, string>  $values
     * @return array{ok: bool, output: string}
     *
     * @throws SshException
     */
    public function saveSettings(Server $server, array $values): array
    {
        $v = self::VERSION;
        $content = base64_encode(self::overrideFile($values));
        $files = [Shell::quote("/etc/php/{$v}/fpm/conf.d/".self::OVERRIDE), Shell::quote("/etc/php/{$v}/cli/conf.d/".self::OVERRIDE)];

        $script = implode("\n", [
            'set -u',
            ...array_map(fn ($f) => "[ -f {$f} ] && cp -p {$f} {$f}.bak || rm -f {$f}.bak; printf '%s' ".Shell::quote($content)." | base64 -d > {$f}", $files),
            "if php-fpm{$v} -t 2>&1; then systemctl reload php{$v}-fpm && echo UPENTRA_OK; else",
            ...array_map(fn ($f) => "  if [ -f {$f}.bak ]; then mv {$f}.bak {$f}; else rm -f {$f}; fi", $files),
            '  echo UPENTRA_RESTORED; exit 1',
            'fi',
            ...array_map(fn ($f) => "rm -f {$f}.bak", $files),
        ]);

        $result = $this->ssh->execute($server, $script, timeout: 60);

        return ['ok' => str_contains($result->output, 'UPENTRA_OK'), 'output' => trim($result->output)];
    }

    public static function installScript(string $extension): string
    {
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException("Extension {$extension} is not on the list.");
        }
        $v = self::VERSION;

        return implode("\n", [
            'set -euo pipefail',
            'export DEBIAN_FRONTEND=noninteractive',
            'apt-get update -q',
            "apt-get install -y -q php{$v}-{$extension}",
            "systemctl reload php{$v}-fpm",
            "php{$v} -m | grep -i -x ".Shell::quote($extension === 'mysql' ? 'mysqli' : $extension).' && echo "Installed '.$extension.'."',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Cli;

use App\Domains\Applications\Models\Application;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;

/**
 * Runs WP-CLI against a WordPress app's files and database. The WordPress image has no
 * WP-CLI, so each batch runs in a throwaway `wordpress:cli` container joined to the site's
 * container (resources/scripts/wordpress/wp-cli.sh.blade.php): unprivileged, resource-limited,
 * without the Docker socket, and with the database settings read on the server.
 */
final class WpCli
{
    public const OUTPUT_LIMIT = 65536;

    /*
     * Markers the wp-cli script prints around each command's output. "#" because Blade turns
     * "@@" into "@"; WpCliTest checks the rendered script prints exactly these.
     */
    public const NOT_RUNNING = '##UPENTRA_NOT_RUNNING';

    public const CMD = '##UPENTRA_CMD';

    public const EXIT = '##UPENTRA_EXIT';

    public const HTTP = '##UPENTRA_HTTP';

    public function __construct(
        private readonly SshService $ssh,
        private readonly ScriptRenderer $scripts,
    ) {}

    /**
     * @param  list<WpCliCommand>  $commands
     *
     * @throws SshException
     */
    public function run(Application $app, array $commands, int $timeout = 120, bool $checkSite = false): WpCliResult
    {
        $script = $this->scripts->render('wordpress.wp-cli', [
            'project' => $app->composeProject(),
            'image' => (string) config('wordpress_security.cli_image'),
            'commands' => array_map(fn (WpCliCommand $c) => $c->args, $commands),
            'limit' => self::OUTPUT_LIMIT,
            'port' => $checkSite ? $app->port_blue : null,
        ]);

        return self::parse($this->ssh->runScript($app->server, $script, timeout: $timeout)->output);
    }

    public static function parse(string $output): WpCliResult
    {
        if (str_contains($output, self::NOT_RUNNING)) {
            return new WpCliResult(false, []);
        }

        $results = [];
        $http = null;
        $current = null;
        $buffer = [];

        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (preg_match('/^'.self::CMD.' (\d+)$/', $line, $m) === 1) {
                $current = (int) $m[1];
                $buffer = [];
            } elseif (preg_match('/^'.self::EXIT.' (\d+) (\d+)$/', $line, $m) === 1 && $current === (int) $m[1]) {
                $results[$current] = ['exit' => (int) $m[2], 'output' => trim(implode("\n", $buffer))];
                $current = null;
            } elseif (preg_match('/^'.self::HTTP.' (\d{3})$/', $line, $m) === 1) {
                $http = $m[1];
            } elseif ($current !== null) {
                $buffer[] = $line;
            }
        }

        ksort($results);

        return new WpCliResult(true, array_values($results), $http);
    }
}

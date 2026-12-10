<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\WordPressSecurity\Cli\WpCli;
use App\Domains\WordPressSecurity\Cli\WpCliCommand;
use App\Domains\WordPressSecurity\Cli\WpCliResult;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Whether security actions may run on a WordPress app right now: not mid-deploy, the server
 * reachable, the WordPress container running, WP-CLI working, WordPress installed, the
 * database connected and the site answering. Every action and scan checks this first.
 *
 * @phpstan-type Readiness array{state: string, message: string, checks: list<array{key: string, label: string, ok: bool}>}
 */
final class WordPressReadiness
{
    public const READY = 'ready';

    public const DEPLOYING_MESSAGE = 'Security monitoring will become available after WordPress deployment is completed.';

    public function __construct(private readonly WpCli $cli) {}

    /** @return Readiness */
    public function check(Application $app, bool $fresh = false): array
    {
        $latest = $app->deployments()->latest('id')->first();
        if ($latest !== null && ! $latest->status->isFinished()) {
            return $this->save($app, 'deploying', self::DEPLOYING_MESSAGE, []);
        }

        $server = $app->server;
        if ($server->status !== ServerStatus::Ready || $server->ssh_unreachable_since !== null) {
            return $this->save($app, 'server_unavailable', "Server {$server->name} isn't reachable right now, so Upentra can't check WordPress.", []);
        }

        $key = self::cacheKey($app);
        if ($fresh) {
            Cache::forget($key);
        }

        /** @var Readiness */
        return Cache::remember($key, (int) config('wordpress_security.readiness_ttl', 60), fn (): array => $this->probe($app));
    }

    public static function forget(Application $app): void
    {
        Cache::forget(self::cacheKey($app));
    }

    /** @return Readiness */
    private function probe(Application $app): array
    {
        try {
            $result = $this->cli->run($app, [WpCliCommand::isInstalled(), WpCliCommand::siteUrl()], timeout: 90, checkSite: true);
        } catch (SshException) {
            return $this->save($app, 'server_unavailable', "Upentra couldn't connect to {$app->server->name} to check WordPress.", []);
        }

        return $this->save($app, ...$this->verdict($result));
    }

    /** @return array{0: string, 1: string, 2: list<array{key: string, label: string, ok: bool}>} */
    private function verdict(WpCliResult $result): array
    {
        $check = fn (string $key, string $label, bool $ok) => ['key' => $key, 'label' => $label, 'ok' => $ok];

        if (! $result->running) {
            return ['not_running', "WordPress isn't running. Start the app from Runtime & Containers, then check again.", [$check('running', 'WordPress container running', false)]];
        }

        $installed = $result->at(0);
        $siteUrl = $result->at(1);
        $checks = [$check('running', 'WordPress container running', true)];

        // Docker couldn't start the WP-CLI container at all (image pull or runtime failure).
        if ($installed === null || $siteUrl === null || $installed['exit'] >= 125) {
            return ['cli_unavailable', "WP-CLI couldn't start on the server. Check the server's Docker and network, then try again.", [...$checks, $check('cli', 'WP-CLI available', false)]];
        }
        $checks[] = $check('cli', 'WP-CLI available', true);

        if (str_contains($installed['output'].$siteUrl['output'], 'Error establishing a database connection')) {
            return ['db_unreachable', "WordPress can't reach its database. Check that the app's database container is running.", [...$checks, $check('database', 'Database connected', false)]];
        }

        if ($installed['exit'] !== 0) {
            return ['not_installed', "WordPress isn't installed yet. Finish its installer in your browser, then check again.", [...$checks, $check('installed', 'WordPress installed', false)]];
        }
        $checks[] = $check('installed', 'WordPress installed', true);
        $checks[] = $check('database', 'Database connected', $siteUrl['exit'] === 0);

        $status = (int) ($result->httpStatus ?? '0');
        if ($status === 0 || $status >= 500) {
            return ['site_unreachable', "The site isn't answering (HTTP ".($result->httpStatus ?? '000').'). Check Runtime Logs for errors.', [...$checks, $check('site', 'Site answering', false)]];
        }

        return [self::READY, 'WordPress is running and ready for security checks.', [...$checks, $check('site', 'Site answering', true)]];
    }

    /**
     * @param  list<array{key: string, label: string, ok: bool}>  $checks
     * @return Readiness
     */
    private function save(Application $app, string $state, string $message, array $checks): array
    {
        $readiness = ['state' => $state, 'message' => $message, 'checks' => $checks];

        WpSecurityState::for($app)->forceFill(['readiness' => [...$readiness, 'checked_at' => Date::now()->toIso8601String()]])->save();

        return $readiness;
    }

    private static function cacheKey(Application $app): string
    {
        return "wp-security:readiness:{$app->id}";
    }
}

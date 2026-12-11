<?php

declare(strict_types=1);

namespace App\Domains\Applications\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;

/**
 * What the server says about an app's Laravel services, rather than what Upentra stored:
 * whether the package is in the live release, /horizon has its routes and login, the
 * Supervisor program runs, and Horizon or Reverb answer. Read-only; not a server task.
 */
final class LaravelServiceStatus
{
    public const SERVICES = ['queue', 'horizon', 'reverb'];

    public function __construct(
        private readonly LaravelAppSetup $setup,
        private readonly ScriptRenderer $scripts,
        private readonly SshService $ssh,
    ) {}

    /**
     * @return array<string, array{state: 'off'|'queued'|'installing'|'running'|'problem'|'unknown', message: string}>
     */
    public function check(Application $app): array
    {
        $result = $this->checkServer($app);

        foreach ($result as $service => $status) {
            if ($status['state'] === 'off') {
                continue;
            }
            if (LaravelAppSetup::pending($app, $service)) {
                $result[$service] = ['state' => 'installing', 'message' => "Installing on {$app->server->name}. This takes a few minutes."];
            } elseif ($status['state'] !== 'running' && ($error = LaravelAppSetup::lastError($app, $service)) !== null) {
                $result[$service] = ['state' => 'problem', 'message' => $error.' Click Repair to try again.'];
            }
        }

        return $result;
    }

    /**
     * Plugins whose install is still running or last failed, by package.
     *
     * @return array<string, array{state: 'installing'|'problem', message: string}>
     */
    public function plugins(Application $app): array
    {
        $result = [];
        foreach ($app->laravel_plugins ?? [] as $package) {
            if (LaravelAppSetup::pending($app, $package)) {
                $result[$package] = ['state' => 'installing', 'message' => 'Installing…'];
            } elseif (($error = LaravelAppSetup::lastError($app, $package)) !== null) {
                $result[$package] = ['state' => 'problem', 'message' => $error];
            }
        }

        return $result;
    }

    /**
     * @return array<string, array{state: 'off'|'queued'|'running'|'problem'|'unknown', message: string}>
     */
    private function checkServer(Application $app): array
    {
        $enabled = array_values(array_filter(self::SERVICES, fn (string $s) => ($app->laravel_services[$s] ?? false) === true));
        $result = [];
        foreach (self::SERVICES as $service) {
            $result[$service] = ['state' => 'off', 'message' => 'Off.'];
        }

        if ($enabled === []) {
            return $result;
        }

        if (! $this->setup->isLive($app)) {
            foreach ($enabled as $service) {
                $result[$service] = ['state' => 'queued', 'message' => 'Installed and started on the first deployment.'];
            }

            return $result;
        }

        $states = $app->server->status === ServerStatus::Ready ? $this->probe($app, $enabled) : [];

        foreach ($enabled as $service) {
            $state = $states[$service] ?? $states['all'] ?? null;
            $result[$service] = $state === 'running'
                ? ['state' => 'running', 'message' => 'Running.']
                : ($state === null
                    ? ['state' => 'unknown', 'message' => "Couldn't check {$app->server->name} right now."]
                    : ['state' => 'problem', 'message' => self::message($service, $state, $app)]);
        }

        return $result;
    }

    /**
     * @param  list<string>  $services
     * @return array<string, string> service (or `all`) => state the script printed
     */
    private function probe(Application $app, array $services): array
    {
        $checks = [];
        foreach ($services as $service) {
            $checks[$service] = [
                'program' => $this->setup->workerFor($app, $service)?->programName(),
                'htpasswd' => "/etc/nginx/upentra/{$app->slug}.horizon.htpasswd",
                'port' => (int) ($app->laravel_services['reverb_port'] ?? 8080),
            ];
        }

        $script = $this->scripts->render('deploy.laravel-service-status', [
            'current' => $app->path().'/current',
            'phpBin' => PhpVersionManager::binaryFor($app->phpVersion()),
            'services' => $checks,
        ]);

        try {
            $output = $this->ssh->runScript($app->server, $script, timeout: 60)->output;
        } catch (SshException) {
            return [];
        }

        preg_match_all('/^::status:: (all|queue|horizon|reverb) ([a-z_]+)\s*$/m', $output, $matches, PREG_SET_ORDER);

        $states = [];
        foreach ($matches as [, $service, $state]) {
            $states[$service] = $state;
        }

        return $states;
    }

    private static function message(string $service, string $state, Application $app): string
    {
        $label = 'Laravel '.ucfirst($service);
        $repair = 'Click Repair to install it again.';

        return match ($state) {
            'no_release' => "No live release found on {$app->server->name}. Deploy the app first.",
            'not_installed' => "laravel/{$service} is not in the live release. {$repair}",
            'no_route' => "/horizon is not registered in the live release, so it returns 404. {$repair}",
            'no_login' => "nginx doesn't ask for the Horizon login yet. {$repair}",
            'no_worker' => "{$label} has no Supervisor program. {$repair}",
            'stopped' => "{$label}'s Supervisor program isn't running. Check its log on the Processes page, then Repair.",
            'inactive' => "Horizon's process runs, but Horizon reports it is inactive. Check that Redis runs and QUEUE_CONNECTION is redis.",
            'not_listening' => 'Reverb is not answering on port '.((int) ($app->laravel_services['reverb_port'] ?? 8080)).'.',
            default => "{$label} isn't running.",
        };
    }
}

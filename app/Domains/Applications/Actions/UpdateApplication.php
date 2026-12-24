<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\PortAllocator;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Services\SiteConfig;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Services\PhpVersionManager;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Updates how an app deploys and serves traffic. Nginx-level settings (upload limits,
 * timeouts, HTTPS redirect, security headers, HTTP Basic Auth, maintenance mode) are
 * applied immediately to the live server when the app has already been deployed.
 */
final class UpdateApplication
{
    private const NGINX_FIELDS = [
        'web_directory',
        'php_version',
        'php_memory_limit',
        'client_max_body_size',
        'proxy_read_timeout',
        'force_https',
        'security_headers',
        'maintenance_mode',
        'basic_auth_enabled',
        'basic_auth_user',
        'basic_auth_password_hash',
    ];

    public function __construct(
        private readonly PortAllocator $ports,
        private readonly AuditLogger $audit,
        private readonly SiteConfig $siteConfig,
        private readonly ScriptRenderer $scripts,
        private readonly SshService $ssh,
        private readonly PhpVersionManager $php,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return bool whether live Nginx configuration was reloaded on the server
     */
    public function handle(Application $app, array $input): bool
    {
        $typeValue = isset($input['type']) && is_string($input['type']) ? $input['type'] : $app->type->value;
        $type = AppType::from($typeValue);

        $basicAuthEnabled = array_key_exists('basic_auth_enabled', $input)
            ? (bool) $input['basic_auth_enabled']
            : $app->basic_auth_enabled;
        $basicAuthUser = array_key_exists('basic_auth_user', $input)
            ? (trim((string) $input['basic_auth_user']) ?: null)
            : $app->basic_auth_user;
        $rawPassword = isset($input['basic_auth_password']) ? trim((string) $input['basic_auth_password']) : '';

        if ($basicAuthEnabled) {
            if ($basicAuthUser === null) {
                throw ValidationException::withMessages(['basic_auth_user' => 'Enter a username for HTTP Basic Auth.']);
            }
            if ($rawPassword === '' && ($app->basic_auth_password_hash === null || $app->basic_auth_password_hash === '')) {
                throw ValidationException::withMessages(['basic_auth_password' => 'Enter a password to enable HTTP Basic Auth.']);
            }
        }

        $changes = [];

        DB::transaction(function () use ($app, $input, $type, $basicAuthEnabled, $basicAuthUser, $rawPassword, &$changes): void {
            if ($type->needsPorts() && $app->port_blue === null) {
                [$blue, $green] = $this->ports->allocate($app->server);
                $app->forceFill(['port_blue' => $blue, 'port_green' => $green]);
            }

            $attributes = [
                'name' => isset($input['name']) && is_string($input['name']) && trim($input['name']) !== ''
                    ? trim($input['name'])
                    : $app->name,
                'branch' => isset($input['branch']) && is_string($input['branch'])
                    ? $input['branch']
                    : $app->branch,
                'auto_deploy' => array_key_exists('auto_deploy', $input)
                    ? (bool) $input['auto_deploy']
                    : $app->auto_deploy,
                'health_check_path' => isset($input['health_check_path']) && is_string($input['health_check_path'])
                    ? $input['health_check_path']
                    : $app->health_check_path,
                'type' => $type,
                'detected_type' => $type === AppType::Auto ? $app->detected_type : $type,
            ];

            if (array_key_exists('web_directory', $input)) {
                $webDir = trim((string) ($input['web_directory'] ?? ''));
                $attributes['web_directory'] = $webDir !== '' ? $webDir : null;
            }

            if (array_key_exists('deploy_script', $input)) {
                $script = trim((string) ($input['deploy_script'] ?? ''));
                $attributes['deploy_script'] = $script !== '' ? $script : null;
            }

            if (array_key_exists('build_boost', $input)) {
                $attributes['build_boost'] = BoostSize::tryFrom((string) ($input['build_boost'] ?? ''));
            }

            foreach (['build_command', 'start_command', 'dockerfile_path'] as $field) {
                if (array_key_exists($field, $input)) {
                    $command = trim((string) ($input[$field] ?? ''));
                    $attributes[$field] = $command !== '' ? $command : null;
                }
            }

            if (array_key_exists('build_with', $input)) {
                $attributes['build_with'] = in_array($input['build_with'], Application::BUILD_WITH, true) ? $input['build_with'] : null;
            }

            if (array_key_exists('container_port', $input)) {
                $attributes['container_port'] = $input['container_port'] !== null && $input['container_port'] !== '' ? (int) $input['container_port'] : null;
            }

            $attributes += Arr::only($input, ['php_version', 'php_memory_limit']);

            if (isset($input['client_max_body_size']) && is_string($input['client_max_body_size'])) {
                $attributes['client_max_body_size'] = $input['client_max_body_size'];
            }

            if (isset($input['proxy_read_timeout'])) {
                $attributes['proxy_read_timeout'] = (int) $input['proxy_read_timeout'];
            }

            if (array_key_exists('force_https', $input)) {
                $attributes['force_https'] = (bool) $input['force_https'];
            }

            if (array_key_exists('security_headers', $input)) {
                $attributes['security_headers'] = (bool) $input['security_headers'];
            }

            if (array_key_exists('maintenance_mode', $input)) {
                $attributes['maintenance_mode'] = (bool) $input['maintenance_mode'];
            }

            $attributes['basic_auth_enabled'] = $basicAuthEnabled;
            $attributes['basic_auth_user'] = $basicAuthUser;
            if ($rawPassword !== '') {
                $attributes['basic_auth_password_hash'] = password_hash($rawPassword, PASSWORD_BCRYPT);
            }

            $app->forceFill($attributes)->save();
            $changes = $app->getChanges();
        });

        $this->audit->record('app.updated', $app, Arr::except($changes, ['basic_auth_password_hash']));

        $nginxTouched = array_intersect(array_keys($changes), self::NGINX_FIELDS) !== [];
        $hasLiveDeploy = $app->deployments()->where('status', DeploymentStatus::Completed)->exists();

        if ($nginxTouched && $hasLiveDeploy && $app->server->status === ServerStatus::Ready) {
            $effectiveType = $app->effectiveType() ?? $app->type;
            $data = $this->siteConfig->installData($app, $effectiveType, null, null);
            $script = $this->scripts->render('deploy.install-site', $data);

            try {
                // Before nginx sends the live site to the new PHP version.
                if (array_key_exists('php_version', $changes) && $effectiveType === AppType::Laravel && AppDatabaseProvisioner::usesPostgres($app)) {
                    try {
                        $this->php->ensurePgsql($app->server, $app->phpVersion());
                    } catch (RuntimeException $e) {
                        throw $e instanceof SshException ? $e : ValidationException::withMessages(['settings' => "Settings saved, but the live site still runs on the previous PHP version. {$e->getMessage()}"]);
                    }
                }

                $result = $this->ssh->runScript($app->server, $script, timeout: 45);
                if ($result->exitCode !== 0) {
                    throw ValidationException::withMessages([
                        'settings' => 'Settings saved, but Nginx rejected the live reload: '.trim($result->output),
                    ]);
                }

                return true;
            } catch (SshException $e) {
                throw ValidationException::withMessages([
                    'settings' => "Settings saved, but could not reach {$app->server->name} to reload Nginx: {$e->getMessage()}",
                ]);
            }
        }

        return false;
    }
}

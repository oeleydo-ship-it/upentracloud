<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\AppDashboards;
use App\Domains\Applications\Services\ProjectDetector;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Domains\Services\OriginCertificate;
use App\Domains\Domains\Services\PreviewUrl;

/** Builds the nginx site for an app from its type, runtime settings and domains. */
final class SiteConfig
{
    public function __construct(
        private readonly ProjectDetector $detector,
        private readonly OriginCertificate $origin,
    ) {}

    /**
     * Data for the `deploy.install-site` script: the rendered site, htpasswd credentials when
     * Basic Auth is active, plus the Cloudflare origin certificate when needed.
     *
     * @param  array<string, mixed>|null  $package
     * @return array{slug: string, config: string, upstreamPort: int|null, originCertificate: string|null, originKey: string|null, htpasswd: string|null, dashboardHtpasswd: array<string, string|null>}
     */
    public function installData(Application $app, AppType $type, ?array $package, ?int $upstreamPort): array
    {
        $origin = self::originHosts($app) !== [] ? $this->origin->current() : null;
        $hasBasicAuth = $app->basic_auth_enabled
            && $app->basic_auth_user !== null
            && $app->basic_auth_user !== ''
            && $app->basic_auth_password_hash !== null
            && $app->basic_auth_password_hash !== '';

        return [
            'slug' => $app->slug,
            'config' => $this->render($app, $type, $package),
            'upstreamPort' => $upstreamPort,
            'originCertificate' => $origin === null ? null : base64_encode($origin['certificate']),
            'originKey' => $origin === null ? null : base64_encode($origin['key']),
            'htpasswd' => $hasBasicAuth
                ? base64_encode("{$app->basic_auth_user}:{$app->basic_auth_password_hash}\n")
                : null,
            // One htpasswd per dashboard (horizon, pulse); null removes it from the server.
            'dashboardHtpasswd' => self::dashboardHtpasswd($app, $type),
        ];
    }

    /** @return array<string, string|null> */
    private static function dashboardHtpasswd(Application $app, AppType $type): array
    {
        $files = [];
        foreach (AppDashboards::NAMES as $name) {
            $files[$name] = $type === AppType::Laravel && AppDashboards::isProtected($app, $name)
                ? base64_encode(AppDashboards::username($app, $name).':'.password_hash((string) AppDashboards::password($app, $name), PASSWORD_BCRYPT)."\n")
                : null;
        }

        return $files;
    }

    /** @return list<string> */
    private static function originHosts(Application $app): array
    {
        return array_values($app->domains()->whereNotNull('verified_at')->where('certificate_status', 'cloudflare')->pluck('hostname')->all());
    }

    public static function internalHostname(Application $app): string
    {
        return $app->slug.'.'.config('deployments.internal_domain');
    }

    /**
     * @param  array<string, mixed>|null  $package  package.json of the release (React build folder)
     */
    public function render(Application $app, AppType $type, ?array $package = null): string
    {
        /** @var list<string> $domains */
        $domains = array_values($app->domains()->whereNotNull('verified_at')->orderBy('id')->pluck('hostname')->all());
        $names = [self::internalHostname($app), ...$domains];
        // "Disable Upentra Preview URL": the free address stays a server name nginx knows,
        // but only for a 404, so it never reaches the app (nor the server's default site).
        /** @var list<string> $disabled */
        $disabled = PreviewUrl::hidden($app)
            ? array_values($app->domains()->whereNotNull('verified_at')->where('kind', 'platform')->pluck('hostname')->all())
            : [];
        /** @var list<string> $certificates */
        $certificates = array_values($app->domains()->whereNotNull('verified_at')->where('certificate_status', 'issued')->pluck('hostname')->all());
        // Only once the origin certificate exists: nginx -t fails on a missing certificate file.
        $origin = $this->origin->current() === null ? [] : self::originHosts($app);

        $runtimeOptions = [
            'clientMaxBodySize' => $app->client_max_body_size ?: '64m',
            'proxyReadTimeout' => $app->proxy_read_timeout > 0 ? $app->proxy_read_timeout : 300,
            'forceHttps' => $app->force_https,
            'securityHeaders' => $app->security_headers,
            'basicAuth' => $app->basic_auth_enabled
                && $app->basic_auth_user !== null
                && $app->basic_auth_user !== ''
                && $app->basic_auth_password_hash !== null
                && $app->basic_auth_password_hash !== '',
            'maintenanceMode' => $app->maintenance_mode,
            'dashboards' => AppDashboards::protectedNames($app),
            'noIndex' => $app->staging_for_id !== null,
            // Laravel Reverb's websocket path and HTTP API, proxied to its local port.
            'disabled' => $disabled,
            'reverbPort' => ($app->laravel_services['reverb'] ?? false) === true && isset($app->laravel_services['reverb_port'])
                ? (int) $app->laravel_services['reverb_port']
                : null,
        ];

        return NginxSite::render(match (true) {
            $type->isProxied() => ['slug' => $app->slug, 'mode' => 'proxy', 'serverNames' => $names, 'certificates' => $certificates, 'origin' => $origin, ...$runtimeOptions],
            $type === AppType::Laravel => ['slug' => $app->slug, 'mode' => 'php', 'serverNames' => $names, 'webDirectory' => $app->web_directory ?? 'public', 'phpVersion' => $app->phpVersion(), 'phpMemoryLimit' => $app->php_memory_limit, 'certificates' => $certificates, 'origin' => $origin, ...$runtimeOptions],
            default => ['slug' => $app->slug, 'mode' => 'static', 'serverNames' => $names, 'webDirectory' => $this->webDirectory($app, $type, $package), 'spa' => $type === AppType::React, 'certificates' => $certificates, 'origin' => $origin, ...$runtimeOptions],
        });
    }

    /**
     * @param  array<string, mixed>|null  $package
     */
    public function webDirectory(Application $app, AppType $type, ?array $package): string
    {
        return $app->web_directory ?? match ($type) {
            AppType::Laravel => 'public',
            AppType::React => $this->detector->buildDirectory($package ?? []),
            default => '.',
        };
    }
}

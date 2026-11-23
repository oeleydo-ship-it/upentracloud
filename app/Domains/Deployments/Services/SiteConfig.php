<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Services;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\ProjectDetector;
use App\Domains\Deployments\Scripts\NginxSite;
use App\Domains\Domains\Services\OriginCertificate;

/** Builds the nginx site for an app from its type and domains. */
final class SiteConfig
{
    public function __construct(
        private readonly ProjectDetector $detector,
        private readonly OriginCertificate $origin,
    ) {}

    /**
     * Data for the `deploy.install-site` script: the rendered site, plus the Cloudflare
     * origin certificate when the site serves a free address behind the proxy.
     *
     * @param  array<string, mixed>|null  $package
     * @return array{slug: string, config: string, upstreamPort: int|null, originCertificate: string|null, originKey: string|null}
     */
    public function installData(Application $app, AppType $type, ?array $package, ?int $upstreamPort): array
    {
        $origin = self::originHosts($app) !== [] ? $this->origin->current() : null;

        return [
            'slug' => $app->slug,
            'config' => $this->render($app, $type, $package),
            'upstreamPort' => $upstreamPort,
            'originCertificate' => $origin === null ? null : base64_encode($origin['certificate']),
            'originKey' => $origin === null ? null : base64_encode($origin['key']),
        ];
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
        /** @var list<string> $certificates */
        $certificates = array_values($app->domains()->whereNotNull('verified_at')->where('certificate_status', 'issued')->pluck('hostname')->all());
        // Only once the origin certificate exists: nginx -t fails on a missing certificate file.
        $origin = $this->origin->current() === null ? [] : self::originHosts($app);

        return NginxSite::render(match (true) {
            $type->isProxied() => ['slug' => $app->slug, 'mode' => 'proxy', 'serverNames' => $names, 'certificates' => $certificates, 'origin' => $origin],
            $type === AppType::Laravel => ['slug' => $app->slug, 'mode' => 'php', 'serverNames' => $names, 'webDirectory' => $app->web_directory ?? 'public', 'certificates' => $certificates, 'origin' => $origin],
            default => ['slug' => $app->slug, 'mode' => 'static', 'serverNames' => $names, 'webDirectory' => $this->webDirectory($app, $type, $package), 'spa' => $type === AppType::React, 'certificates' => $certificates, 'origin' => $origin],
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

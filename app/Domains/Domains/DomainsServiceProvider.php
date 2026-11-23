<?php

declare(strict_types=1);

namespace App\Domains\Domains;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Actions\VerifyDomain;
use App\Domains\Domains\Console\CheckCertificates;
use App\Domains\Domains\Console\UseCloudflareProxy;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Contracts\DnsResolver;
use App\Domains\Domains\Drivers\CloudflareDns;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\SystemDnsResolver;
use App\Domains\Shared\DomainServiceProvider;

final class DomainsServiceProvider extends DomainServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(DnsProvider::class, fn () => config('domains.dns_driver') === 'cloudflare'
            ? new CloudflareDns((string) config('domains.cloudflare.token'), (string) config('domains.cloudflare.zone_id'))
            : new FakeDns);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);

        // Registered before SourceControl's hook (provider order), so a DNS failure stops
        // app creation before anything is added to GitHub.
        $this->app->afterResolving(CreateApplication::class, function (CreateApplication $create): void {
            $create->afterCreate(function (Application $app): void {
                $this->app->make(CreatePlatformDomain::class)->handle($app);
            });
        });

        // A newly verified domain of a deployed app gets its certificate right away; apps
        // that haven't deployed yet get theirs after the first successful deploy.
        $this->app->afterResolving(VerifyDomain::class, function (VerifyDomain $verify): void {
            $verify->afterVerified(function (Domain $domain): void {
                if ($domain->application->deployments()->where('status', DeploymentStatus::Completed)->exists()) {
                    IssueCertificate::dispatch($domain->id);
                }
            });
        });
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCertificates::class, UseCloudflareProxy::class]);
        }
    }
}

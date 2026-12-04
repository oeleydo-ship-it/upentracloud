<?php

declare(strict_types=1);

namespace App\Domains\Providers;

use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Drivers\ContaboProvider;
use App\Domains\Providers\Drivers\DigitalOceanProvider;
use App\Domains\Providers\Drivers\FakeProvider;
use App\Domains\Providers\Drivers\HetznerProvider;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\OAuth\DigitalOceanOAuth;
use Illuminate\Contracts\Container\Container;

/** Resolves the driver for a provider account or type. */
final class ProviderManager
{
    public function __construct(private readonly Container $container) {}

    /** OAuth accounts get their access token renewed first when it is close to expiring. */
    public function for(ProviderAccount $account): CloudProvider
    {
        $account = $this->container->make(DigitalOceanOAuth::class)->refreshIfNeeded($account);

        return $this->forType($account->type, $account->credentials);
    }

    /**
     * @param  array<string, string>  $credentials
     *
     * @throws ProviderException when the type is not available in this environment
     */
    public function forType(ProviderType $type, array $credentials): CloudProvider
    {
        if (! in_array($type, ProviderType::available(), true)) {
            throw new ProviderException("The {$type->label()} provider is not available here.");
        }

        return match ($type) {
            ProviderType::DigitalOcean => new DigitalOceanProvider((string) ($credentials['token'] ?? '')),
            ProviderType::Hetzner => new HetznerProvider((string) ($credentials['token'] ?? '')),
            ProviderType::Contabo => new ContaboProvider(array_map('strval', $credentials)),
            ProviderType::Fake => $this->container->make(FakeProvider::class),
        };
    }
}

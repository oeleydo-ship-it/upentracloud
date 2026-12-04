<?php

declare(strict_types=1);

namespace App\Domains\Providers\Enums;

enum ProviderType: string
{
    case DigitalOcean = 'digitalocean';
    case Hetzner = 'hetzner';
    case Contabo = 'contabo';
    /** In-memory driver for local development and tests only. */
    case Fake = 'fake';

    public function label(): string
    {
        return match ($this) {
            self::DigitalOcean => 'DigitalOcean',
            self::Hetzner => 'Hetzner Cloud',
            self::Contabo => 'Contabo',
            self::Fake => 'Fake (local only)',
        };
    }

    /**
     * Types offered to users in this environment.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return app()->environment(['local', 'testing'])
            ? [self::DigitalOcean, self::Hetzner, self::Contabo, self::Fake]
            : [self::DigitalOcean, self::Hetzner, self::Contabo];
    }

    /**
     * Whether the provider's API lists sizes and prices. Contabo's doesn't: a super admin
     * enters its products, and the catalog sync leaves them alone.
     */
    public function listsSizes(): bool
    {
        return $this !== self::Contabo;
    }

    /** Contabo sells monthly contracts: no hourly billing, and deleting a server cancels it. */
    public function billsMonthly(): bool
    {
        return $this === self::Contabo;
    }

    /** How long to wait for a new server to get an IP. Contabo can take much longer. */
    public function provisioningTimeoutMinutes(): int
    {
        return $this === self::Contabo ? 60 : 10;
    }

    /**
     * The fields an account of this type is connected with.
     *
     * @return list<array{key: string, label: string, secret: bool}>
     */
    public function credentialFields(): array
    {
        return match ($this) {
            self::Contabo => [
                ['key' => 'client_id', 'label' => 'Client ID', 'secret' => false],
                ['key' => 'client_secret', 'label' => 'Client secret', 'secret' => true],
                ['key' => 'api_user', 'label' => 'API user (email)', 'secret' => false],
                ['key' => 'api_password', 'label' => 'API password', 'secret' => true],
            ],
            default => [['key' => 'token', 'label' => 'API token', 'secret' => true]],
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Providers\Enums;

enum ProviderType: string
{
    case DigitalOcean = 'digitalocean';
    case Hetzner = 'hetzner';
    /** In-memory driver for local development and tests only. */
    case Fake = 'fake';

    public function label(): string
    {
        return match ($this) {
            self::DigitalOcean => 'DigitalOcean',
            self::Hetzner => 'Hetzner Cloud',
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
            ? [self::DigitalOcean, self::Hetzner, self::Fake]
            : [self::DigitalOcean, self::Hetzner];
    }
}

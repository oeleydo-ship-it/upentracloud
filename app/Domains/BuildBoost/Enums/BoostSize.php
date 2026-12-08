<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Enums;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Providers\Enums\ProviderType;
use InvalidArgumentException;

/** The machine a boosted build runs on. */
enum BoostSize: string
{
    case Gb8 = '8gb';
    case Gb16 = '16gb';

    public function label(): string
    {
        return match ($this) {
            self::Gb8 => '8 GB',
            self::Gb16 => '16 GB',
        };
    }

    /** The provider's size slug: 4 vCPU / 8 GB or 8 vCPU / 16 GB. */
    public function providerSize(ProviderType $type): string
    {
        return match ([$this, $type]) {
            [self::Gb8, ProviderType::DigitalOcean] => 's-4vcpu-8gb',
            [self::Gb16, ProviderType::DigitalOcean] => 's-8vcpu-16gb',
            [self::Gb8, ProviderType::Hetzner] => 'cpx31',
            [self::Gb16, ProviderType::Hetzner] => 'cpx41',
            [self::Gb8, ProviderType::Fake] => 'fake-8gb',
            [self::Gb16, ProviderType::Fake] => 'fake-16gb',
            default => throw new InvalidArgumentException("{$type->label()} can't run build machines."),
        };
    }

    public function priceSetting(): PlatformSettingKey
    {
        return match ($this) {
            self::Gb8 => PlatformSettingKey::BuildBoostPrice8gb,
            self::Gb16 => PlatformSettingKey::BuildBoostPrice16gb,
        };
    }

    public function bigger(): ?self
    {
        return match ($this) {
            self::Gb8 => self::Gb16,
            self::Gb16 => null,
        };
    }
}

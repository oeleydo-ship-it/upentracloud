<?php

declare(strict_types=1);

namespace App\Domains\Servers\Enums;

enum ServerMode: string
{
    case Managed = 'managed';
    case OwnProvider = 'own_provider';
    case Byo = 'byo';

    public function label(): string
    {
        return match ($this) {
            self::Managed => 'Managed',
            self::OwnProvider => 'Own provider account',
            self::Byo => 'Your own server',
        };
    }

    public function usesProvider(): bool
    {
        return $this !== self::Byo;
    }
}

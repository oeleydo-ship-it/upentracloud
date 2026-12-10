<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Enums;

enum Severity: string
{
    case Critical = 'critical';
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
    case Info = 'info';

    /** Higher is worse; used for sorting. */
    public function rank(): int
    {
        return match ($this) {
            self::Critical => 4,
            self::High => 3,
            self::Medium => 2,
            self::Low => 1,
            self::Info => 0,
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** From a CVSS rating (None, Low, Medium, High, Critical); unrated advisories count as Medium. */
    public static function fromAdvisory(?string $rating, bool $informational): self
    {
        if ($informational) {
            return self::Info;
        }

        return match (strtolower((string) $rating)) {
            'critical' => self::Critical,
            'high' => self::High,
            'low' => self::Low,
            'none' => self::Info,
            default => self::Medium,
        };
    }
}

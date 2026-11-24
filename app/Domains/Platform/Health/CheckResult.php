<?php

declare(strict_types=1);

namespace App\Domains\Platform\Health;

final readonly class CheckResult
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const DOWN = 'down';

    public function __construct(
        public string $status,
        public string $summary,
    ) {}

    public static function ok(string $summary): self
    {
        return new self(self::OK, $summary);
    }

    public static function warning(string $summary): self
    {
        return new self(self::WARNING, $summary);
    }

    public static function down(string $summary): self
    {
        return new self(self::DOWN, $summary);
    }
}

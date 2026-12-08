<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Support;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;

/** Masks the app's environment values in deploy output, so a build that prints them doesn't leak them. */
final class SecretRedactor
{
    public const MASK = '••••••';

    /** Shorter values are too likely to be ordinary words or numbers. */
    public const MIN_LENGTH = 8;

    /** @param  list<string>  $secrets  longest first */
    private function __construct(private readonly array $secrets) {}

    public static function for(Application $app): self
    {
        $secrets = $app->production()->variables()->get()
            ->map(fn (EnvironmentVariable $v) => (string) $v->value)
            ->filter(fn (string $value) => strlen($value) >= self::MIN_LENGTH)
            ->unique()
            ->sortByDesc(fn (string $value) => strlen($value))
            ->values()
            ->all();

        return new self($secrets);
    }

    public function redact(string $text): string
    {
        return $this->secrets === [] ? $text : str_replace($this->secrets, self::MASK, $text);
    }

    /** The longest secret, for refusing an archive that contains it. */
    public function longest(): ?string
    {
        return $this->secrets[0] ?? null;
    }
}

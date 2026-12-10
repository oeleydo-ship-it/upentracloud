<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Cli;

/** What a batch of WP-CLI commands printed, one entry per command in order. */
final readonly class WpCliResult
{
    /**
     * @param  bool  $running  false when the app's WordPress container wasn't running (nothing ran)
     * @param  list<array{exit: int, output: string}>  $results
     * @param  string|null  $httpStatus  the site's answer on its local port, when asked for
     */
    public function __construct(
        public bool $running,
        public array $results,
        public ?string $httpStatus = null,
    ) {}

    /** @return array{exit: int, output: string}|null */
    public function at(int $index): ?array
    {
        return $this->results[$index] ?? null;
    }

    public function ok(int $index): bool
    {
        return ($this->results[$index]['exit'] ?? 1) === 0;
    }

    /**
     * Decodes the JSON a command printed. WP-CLI may print PHP warnings or notices first,
     * so the last line that starts like JSON is used.
     */
    public function json(int $index): mixed
    {
        $lines = preg_split('/\r?\n/', $this->results[$index]['output'] ?? '') ?: [];

        foreach (array_reverse($lines) as $line) {
            $line = trim($line);
            if ($line !== '' && ($line[0] === '[' || $line[0] === '{')) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }
}

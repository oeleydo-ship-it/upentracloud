<?php

declare(strict_types=1);

namespace App\Domains\Shared\Support;

use Closure;

/**
 * Buffers live command output and flushes it (persist + broadcast) when the buffer
 * reaches 4 KB or a second has passed.
 *
 * SSH output arrives in arbitrary byte chunks, so a multi-byte character can be split.
 * Incomplete trailing bytes wait for the next chunk, invalid bytes are scrubbed, and
 * persisted output keeps the last 1 MB cut on a character boundary, so strict utf8mb4
 * columns and JSON broadcasts never see broken text.
 */
final class LiveOutputBuffer
{
    public const MAX_OUTPUT_BYTES = 1_048_576;

    public const BROADCAST_BYTES = 4096;

    private string $buffer = '';

    private float $lastFlush;

    /**
     * @param  Closure(): string  $stored  current persisted output
     * @param  Closure(string): mixed  $persist  save the full (capped) output
     * @param  Closure(string): void  $broadcast  send one piece of new output
     */
    public function __construct(
        private readonly Closure $stored,
        private readonly Closure $persist,
        private readonly Closure $broadcast,
    ) {
        $this->lastFlush = microtime(true);
    }

    public function write(string $chunk): void
    {
        $this->buffer .= $chunk;

        if (strlen($this->buffer) >= self::BROADCAST_BYTES || microtime(true) - $this->lastFlush >= 1.0) {
            $this->flush();
        }
    }

    /** Flush complete characters; incomplete trailing bytes wait for more output. */
    public function flush(): void
    {
        $cut = self::completeLength($this->buffer);
        $this->emit(substr($this->buffer, 0, $cut));
        $this->buffer = substr($this->buffer, $cut);
    }

    /** Flush everything, including any dangling partial character (scrubbed). */
    public function close(): void
    {
        $this->emit($this->buffer);
        $this->buffer = '';
    }

    private function emit(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        $text = mb_scrub($bytes, 'UTF-8');
        $output = ($this->stored)().$text;

        if (strlen($output) > self::MAX_OUTPUT_BYTES) {
            $output = mb_strcut($output, strlen($output) - self::MAX_OUTPUT_BYTES, self::MAX_OUTPUT_BYTES, 'UTF-8');
        }

        ($this->persist)($output);

        for ($offset = 0; $offset < strlen($text);) {
            $piece = mb_strcut($text, $offset, self::BROADCAST_BYTES, 'UTF-8');

            if ($piece === '') {
                break;
            }

            ($this->broadcast)($piece);
            $offset += strlen($piece);
        }

        $this->lastFlush = microtime(true);
    }

    /** Length of the prefix that ends on a complete UTF-8 character. */
    private static function completeLength(string $bytes): int
    {
        $length = strlen($bytes);

        for ($back = 1; $back <= min(3, $length); $back++) {
            $byte = ord($bytes[$length - $back]);

            if (($byte & 0xC0) === 0x80) {
                continue; // continuation byte: keep looking for the lead byte
            }

            $needed = match (true) {
                $byte >= 0xF0 => 4,
                $byte >= 0xE0 => 3,
                $byte >= 0xC0 => 2,
                default => 1,
            };

            return $back < $needed ? $length - $back : $length;
        }

        return $length;
    }
}

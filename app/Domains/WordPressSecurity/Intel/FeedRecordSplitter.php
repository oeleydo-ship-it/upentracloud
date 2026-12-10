<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Intel;

use Generator;
use UnexpectedValueException;

/**
 * Reads the Wordfence feed (one JSON object of `uuid => record`, tens of megabytes) a chunk
 * at a time and yields one decoded record at a time, so memory stays flat. It tracks only
 * nesting depth and string/escape state; each record is then decoded by json_decode.
 */
final class FeedRecordSplitter
{
    public function __construct(private readonly int $chunkSize = 65536) {}

    /**
     * @return Generator<string, array<string, mixed>>
     *
     * @throws UnexpectedValueException when the file isn't a JSON object of records
     */
    public function records(string $path): Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new UnexpectedValueException('The feed file could not be opened.');
        }

        try {
            $depth = 0;
            $inString = false;
            $escaped = false;
            $started = false;
            $buffer = '';
            $key = '';
            $keyBuffer = null;

            while (! feof($handle)) {
                $chunk = fread($handle, $this->chunkSize);
                if ($chunk === false) {
                    break;
                }

                $length = strlen($chunk);
                for ($i = 0; $i < $length; $i++) {
                    $c = $chunk[$i];

                    if (! $started) {
                        if (ctype_space($c)) {
                            continue;
                        }
                        if ($c !== '{') {
                            throw new UnexpectedValueException('The feed is not a JSON object.');
                        }
                        $started = true;
                        $depth = 1;

                        continue;
                    }

                    if ($depth >= 2) {
                        $buffer .= $c;
                    } elseif ($inString && $keyBuffer !== null && $c !== '"') {
                        $keyBuffer .= $c;
                    }

                    if ($inString) {
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($c === '\\') {
                            $escaped = true;
                        } elseif ($c === '"') {
                            $inString = false;
                            if ($depth === 1 && $keyBuffer !== null) {
                                $key = $keyBuffer;
                                $keyBuffer = null;
                            }
                        }

                        continue;
                    }

                    if ($c === '"') {
                        $inString = true;
                        if ($depth === 1) {
                            $keyBuffer = '';
                        }
                    } elseif ($c === '{' || $c === '[') {
                        if ($depth === 1) {
                            $buffer = $c;
                        }
                        $depth++;
                    } elseif ($c === '}' || $c === ']') {
                        $depth--;
                        if ($depth === 1) {
                            $record = json_decode($buffer, true);
                            if (! is_array($record)) {
                                throw new UnexpectedValueException("Feed record {$key} is not valid JSON.");
                            }
                            yield (string) ($record['id'] ?? $key) => $record;
                            $buffer = '';
                        } elseif ($depth === 0) {
                            return;
                        }
                    }
                }
            }

            if (! $started) {
                throw new UnexpectedValueException('The feed is empty.');
            }
        } finally {
            fclose($handle);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Servers\Terminal;

use Illuminate\Support\Facades\Redis;

/**
 * Messages from the browser to the worker that holds a terminal: keystrokes, resizes,
 * heartbeats, attach and close. Redis list per session; an in-memory list in tests.
 */
class TerminalMailbox
{
    /** Undelivered messages expire with the session (no worker reading them). */
    public const TTL = 7800;

    /** @var array<string, list<array<string, mixed>>> */
    private array $memory = [];

    public function __construct(private readonly bool $inMemory = false) {}

    /** @param  array<string, mixed>  $message */
    public function push(string $session, array $message): void
    {
        if ($this->inMemory) {
            $this->memory[$session][] = $message;

            return;
        }

        $key = self::key($session);
        $redis = Redis::connection();
        $redis->command('rpush', [$key, json_encode($message, JSON_THROW_ON_ERROR)]);
        $redis->command('expire', [$key, self::TTL]);
    }

    /** @return list<array<string, mixed>> */
    public function drain(string $session, int $max = 200): array
    {
        if ($this->inMemory) {
            $messages = array_slice($this->memory[$session] ?? [], 0, $max);
            $this->memory[$session] = array_slice($this->memory[$session] ?? [], $max);

            return $messages;
        }

        // LRANGE + LTRIM in one transaction: works on every Redis version (LPOP with a count
        // needs 6.2+) and only this worker reads the list, so nothing is lost or read twice.
        $key = self::key($session);
        $results = Redis::connection()->transaction(function ($tx) use ($key, $max): void {
            $tx->lrange($key, 0, $max - 1);
            $tx->ltrim($key, $max, -1);
        });
        $raw = is_array($results) && is_array($results[0] ?? null) ? $results[0] : [];

        return array_values(array_filter(array_map(
            fn ($item) => is_string($item) ? json_decode($item, true) : null,
            $raw,
        ), 'is_array'));
    }

    public function forget(string $session): void
    {
        if ($this->inMemory) {
            unset($this->memory[$session]);

            return;
        }

        Redis::connection()->command('del', [self::key($session)]);
    }

    private static function key(string $session): string
    {
        return "terminal:{$session}:in";
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Buffers;

use Illuminate\Support\Facades\Redis;

final class RedisMetricsBuffer implements MetricsBuffer
{
    private const KEY = 'metrics:buffer';

    public function push(array $sample): void
    {
        Redis::connection()->command('rpush', [self::KEY, json_encode($sample, JSON_THROW_ON_ERROR)]);
    }

    public function pop(int $max): array
    {
        $raw = Redis::connection()->command('lpop', [self::KEY, $max]);

        if (! is_array($raw)) {
            return [];
        }

        $samples = [];

        foreach ($raw as $json) {
            $sample = is_string($json) ? json_decode($json, true) : null;

            if (is_array($sample)) {
                $samples[] = $sample;
            }
        }

        return $samples;
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Services;

use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Servers\Models\Server;

/** How much memory a server has: what its agent last reported, else its provider plan. */
final class ServerMemory
{
    public function megabytes(Server $server): ?int
    {
        $reported = $server->latestMetric?->memory_total_mb;

        if ($reported !== null) {
            return (int) $reported;
        }

        if ($server->provider_type === null || $server->size === null) {
            return null;
        }

        $planned = ProviderSize::query()->where('provider_type', $server->provider_type)->where('slug', $server->size)->value('memory_mb');

        return $planned === null ? null : (int) $planned;
    }

    /**
     * The OS keeps some memory for itself, so a "1 GB" server reports a little less;
     * allow 10% below the requirement before refusing.
     */
    public function enough(Server $server, int $requiredMb): bool
    {
        $available = $this->megabytes($server);

        return $available === null || $available >= $requiredMb * 0.9;
    }

    public static function gigabytes(int $megabytes): string
    {
        return (string) round($megabytes / 1024, 1);
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Plugins;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The latest version of a plugin on WordPress.org, cached; null when it can't be learned. */
final class PluginDirectory
{
    private const URL = 'https://api.wordpress.org/plugins/info/1.2/';

    public function latestVersion(string $slug): ?string
    {
        return $this->latestVersions([$slug])[$slug];
    }

    /**
     * Asks WordPress.org about every slug not already cached, all at once.
     *
     * @param  list<string>  $slugs
     * @return array<string, string|null>
     */
    public function latestVersions(array $slugs): array
    {
        $versions = [];
        foreach ($slugs as $slug) {
            $cached = Cache::get(self::cacheKey($slug));
            $versions[$slug] = is_string($cached) ? $cached : null;
        }

        $missing = array_keys(array_filter($versions, fn (?string $v) => $v === null));
        if ($missing === []) {
            return $versions;
        }

        try {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $slug) => $pool->as($slug)->timeout(8)->acceptJson()->get(self::URL, ['action' => 'plugin_information', 'request[slug]' => $slug]),
                $missing,
            ));
        } catch (Throwable) {
            return $versions;
        }

        foreach ($missing as $slug) {
            $response = $responses[$slug] ?? null;
            $version = $response instanceof Response && $response->successful() ? $response->json('version') : null;

            if (is_string($version) && preg_match('/^\d+(\.\d+)*/', $version) === 1) {
                Cache::put(self::cacheKey($slug), $version, now()->addHours(12));
                $versions[$slug] = $version;
            }
        }

        return $versions;
    }

    private static function cacheKey(string $slug): string
    {
        return "wp-security:directory:{$slug}";
    }
}

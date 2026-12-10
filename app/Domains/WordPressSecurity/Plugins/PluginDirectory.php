<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Plugins;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The latest version of a plugin on WordPress.org, cached; null when it can't be learned. */
final class PluginDirectory
{
    private const URL = 'https://api.wordpress.org/plugins/info/1.2/';

    public function latestVersion(string $slug): ?string
    {
        $cached = Cache::get($key = "wp-security:directory:{$slug}");
        if (is_string($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(8)->acceptJson()->get(self::URL, ['action' => 'plugin_information', 'request[slug]' => $slug]);
            $version = $response->successful() ? $response->json('version') : null;
        } catch (Throwable) {
            $version = null;
        }

        if (! is_string($version) || preg_match('/^\d+(\.\d+)*/', $version) !== 1) {
            return null;
        }

        Cache::put($key, $version, now()->addHours(12));

        return $version;
    }
}

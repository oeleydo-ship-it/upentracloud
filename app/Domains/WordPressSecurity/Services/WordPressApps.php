<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Services;

use App\Domains\Applications\Models\Application;

/**
 * The one test for "this app is WordPress": installed from the WordPress or WooCommerce
 * marketplace template. The Security tab, its routes and its jobs all use it; readiness then
 * confirms WordPress really is installed before anything acts on the site.
 */
final class WordPressApps
{
    public const SLUGS = ['wordpress', 'woocommerce'];

    public function isWordPress(Application $app): bool
    {
        if (! $app->isTemplate()) {
            return false;
        }

        $app->loadMissing('templateInstall.template');

        return in_array($app->templateInstall?->template?->slug, self::SLUGS, true);
    }
}

<?php

declare(strict_types=1);

return [
    // WP-CLI runs in a throwaway container of this image next to the site's WordPress
    // container (same files and network). Pinned like the WooCommerce template's setup service.
    'cli_image' => env('UPENTRA_WP_CLI_IMAGE', 'wordpress:cli-3.0.1-php8.3'),

    // How long a readiness result is reused before the server is asked again.
    'readiness_ttl' => 60,
];

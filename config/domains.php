<?php

return [

    // Every app gets a free {slug}-{6 chars}.{platform_domain} address.
    'platform_domain' => env('PLATFORM_DOMAIN', 'upentra.app'),

    // 'cloudflare' or 'fake'. Without a Cloudflare token the fake driver is used, so
    // local and test setups never touch real DNS.
    'dns_driver' => env('DNS_DRIVER', env('CLOUDFLARE_API_TOKEN') ? 'cloudflare' : 'fake'),

    'cloudflare' => [
        'token' => env('CLOUDFLARE_API_TOKEN'),
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
    ],

    // Contact address Let's Encrypt sends expiry notices to.
    'acme_email' => env('ACME_EMAIL', 'ssl@upentra.app'),

    // Custom domains an app can have.
    'max_per_app' => 20,

];

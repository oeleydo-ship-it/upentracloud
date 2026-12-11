<?php

return [

    // Every app gets a free {slug}-{6 chars}.{platform_domain} address.
    'platform_domain' => env('PLATFORM_DOMAIN', 'upentra.app'),

    // 'cloudflare' or 'fake'. Without a Cloudflare token the fake driver is used, so
    // local and test setups never touch real DNS.
    // Without Cloudflare (Super Admin → Platform settings, or the env below), free addresses
    // are {slug}-{6 chars}.{dashed server ip}.sslip.io. Off in tests, which use the fake DNS.
    'sslip' => (bool) env('DOMAINS_SSLIP', env('APP_ENV') !== 'testing'),

    'dns_driver' => env('DNS_DRIVER', env('CLOUDFLARE_API_TOKEN') ? 'cloudflare' : 'fake'),

    'cloudflare' => [
        'token' => env('CLOUDFLARE_API_TOKEN'),
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        // Proxy free addresses through Cloudflare (its edge certificate covers them all;
        // servers use a Cloudflare origin certificate). Run `domains:use-cloudflare-proxy`
        // once to get the origin certificate and move existing addresses.
        'proxy' => (bool) env('CLOUDFLARE_PROXY', true),
    ],

    // Contact address Let's Encrypt sends expiry notices to.
    'acme_email' => env('ACME_EMAIL', 'ssl@upentra.app'),

    // Custom domains an app can have (the free platform address isn't counted).
    'max_per_app' => 1,

];

<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | The addresses of the proxies in front of the panel (Nginx on the same box, a load
    | balancer, Cloudflare), comma separated, CIDR ranges allowed. Only requests from
    | these addresses may set X-Forwarded-For / -Proto, so request()->ip() is the
    | visitor's real address for the team IP allowlist, login throttles, the WAF and the
    | audit log.
    |
    | Examples: "127.0.0.1" (Nginx on this server), "127.0.0.1,10.0.0.0/8" (behind a
    | private load balancer). Leave empty when nothing sits in front. Use "*" only when
    | the panel cannot be reached except through the proxy: otherwise anyone can fake
    | their address.
    |
    | Laravel's TrustProxies middleware reads this key (trustedproxy.proxies).
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: null,

];

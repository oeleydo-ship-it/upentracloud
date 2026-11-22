<?php

return [
    /*
    | Where incoming agent samples wait before FlushMetrics stores them:
    | "redis" (production) or "memory" (tests).
    */
    'buffer' => env('METRICS_BUFFER', 'redis'),
];

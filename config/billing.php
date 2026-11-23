<?php

return [

    // The Stripe Billing Meter that managed-server usage is reported to, in cents, and the
    // metered price (1 cent per unit) added to every subscription.
    'meter_event' => env('STRIPE_USAGE_METER', 'upentra_managed_usage'),
    'metered_price_id' => env('STRIPE_USAGE_PRICE'),

    // Defaults; the super admin can override them in platform settings (billing.*).
    'threshold_cents' => 10000,
    'grace_days' => 7,
    'delete_after_days' => 14,

];

<?php

return [

    // The Stripe Billing Meter that managed-server usage is reported to, in units of
    // $0.00001, and the metered price added to every subscription: create it with
    // unit_amount_decimal = 0.001 (cents per unit), billing scheme per unit, sum.
    'meter_event' => env('STRIPE_USAGE_METER', 'upentra_managed_usage'),
    'metered_price_id' => env('STRIPE_USAGE_PRICE'),

    // Defaults; the super admin can override them in platform settings (billing.*).
    'threshold_cents' => 10000,
    'grace_days' => 7,
    'delete_after_days' => 14,

];

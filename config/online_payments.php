<?php

declare(strict_types=1);

return [
    // Internal conversion only. No live gateway transport exists yet.
    'live_conversion_enabled' => env('BOOKING_PAYMONGO_LIVE_CONVERSION_ENABLED', false),
    'live_merchant_map' => env('BOOKING_PAYMONGO_LIVE_MERCHANT_MAP', ''),
    'sandbox_enabled' => env('BOOKING_PAYMONGO_SANDBOX_ENABLED', false),
    'secret_key' => env('BOOKING_PAYMONGO_TEST_SECRET_KEY'),
    // Same single synthetic hotel as the existing signed sandbox webhook.
    'hotel_id' => env('PAYMONGO_SANDBOX_HOTEL_ID'),
    'return_url' => env('BOOKING_PAYMONGO_SANDBOX_RETURN_URL'),
    'methods' => env('BOOKING_PAYMONGO_SANDBOX_METHODS', 'gcash,paymaya,card'),
];

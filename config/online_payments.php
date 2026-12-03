<?php

declare(strict_types=1);

return [
    // Explicit release authorization: empty means no new real financial operations.
    'live_release_hotel_ids' => env('BOOKING_PAYMONGO_LIVE_RELEASE_HOTEL_IDS', ''),
    'live_refund_release_hotel_ids' => env('BOOKING_PAYMONGO_LIVE_REFUND_RELEASE_HOTEL_IDS', ''),
    // Independent live gates. Leave checkout disabled until full finance acceptance.
    'live_webhook_enabled' => env('BOOKING_PAYMONGO_LIVE_WEBHOOK_ENABLED', false),
    'live_webhook_worker_enabled' => env('BOOKING_PAYMONGO_LIVE_WEBHOOK_WORKER_ENABLED', false),
    'live_checkout_enabled' => env('BOOKING_PAYMONGO_LIVE_CHECKOUT_ENABLED', false),
    'live_retrieval_enabled' => env('BOOKING_PAYMONGO_LIVE_RETRIEVAL_ENABLED', false),
    'live_credentials' => env('BOOKING_PAYMONGO_LIVE_CREDENTIALS_JSON', '{}'),
    'live_refund_submission_enabled' => env('BOOKING_PAYMONGO_LIVE_REFUND_SUBMISSION_ENABLED', false),
    'live_recovery_disposition_enabled' => env('BOOKING_PAYMONGO_LIVE_RECOVERY_DISPOSITION_ENABLED', false),
    'live_booking_refund_enabled' => env('BOOKING_PAYMONGO_LIVE_BOOKING_REFUND_ENABLED', false),
    'live_chargeback_history_enabled' => env('BOOKING_PAYMONGO_LIVE_CHARGEBACK_HISTORY_ENABLED', false),
    'live_dispute_recovery_enabled' => env('BOOKING_PAYMONGO_LIVE_DISPUTE_RECOVERY_ENABLED', false),
    'live_chargeback_enabled' => env('BOOKING_PAYMONGO_LIVE_CHARGEBACK_ENABLED', false),
    'live_refund_posting_enabled' => env('BOOKING_PAYMONGO_LIVE_REFUND_POSTING_ENABLED', false),
    'live_exception_import_enabled' => env('BOOKING_PAYMONGO_LIVE_EXCEPTION_IMPORT_ENABLED', false),
    'live_mixed_payout_enabled' => env('BOOKING_PAYMONGO_LIVE_MIXED_PAYOUT_ENABLED', false),
    'live_payout_return_enabled' => env('BOOKING_PAYMONGO_LIVE_PAYOUT_RETURN_ENABLED', false),
    'live_payout_enabled' => env('BOOKING_PAYMONGO_LIVE_PAYOUT_ENABLED', false),
    'deposit_application_enabled' => env('BOOKING_PAYMONGO_DEPOSIT_APPLICATION_ENABLED', false),
    'live_conversion_enabled' => env('BOOKING_PAYMONGO_LIVE_CONVERSION_ENABLED', false),
    'live_merchant_map' => env('BOOKING_PAYMONGO_LIVE_MERCHANT_MAP', ''),
    // Internal conversion only: no public prepaid endpoint in this release.
    'multi_room_payout_enabled' => env('BOOKING_MULTI_ROOM_PAYOUT_ENABLED', false),
    'multi_room_deposit_application_enabled' => env('BOOKING_MULTI_ROOM_DEPOSIT_APPLICATION_ENABLED', false),
    'multi_room_live_conversion_enabled' => env('BOOKING_MULTI_ROOM_LIVE_CONVERSION_ENABLED', false),
    'multi_room_sandbox_enabled' => env('BOOKING_MULTI_ROOM_SANDBOX_ENABLED', false),
    'sandbox_enabled' => env('BOOKING_PAYMONGO_SANDBOX_ENABLED', false),
    'secret_key' => env('BOOKING_PAYMONGO_TEST_SECRET_KEY'),
    // Same single synthetic hotel as the existing signed sandbox webhook.
    'hotel_id' => env('PAYMONGO_SANDBOX_HOTEL_ID'),
    'return_url' => env('BOOKING_PAYMONGO_SANDBOX_RETURN_URL'),
    'methods' => env('BOOKING_PAYMONGO_SANDBOX_METHODS', 'gcash,paymaya,card'),
];

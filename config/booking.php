<?php

declare(strict_types=1);

return [
    // Complimentary accommodation is opt-in; keep disabled until regression acceptance.
    'complimentary_enabled' => (bool) env('BOOKING_COMPLIMENTARY_ENABLED', false),
    // Read-only pilot; never enables booking creation or payment.
    'public_catalog_enabled' => env('BOOKING_PUBLIC_CATALOG_ENABLED', false),
    'public_catalog_hotel_ids' => env('BOOKING_PUBLIC_CATALOG_HOTEL_IDS', ''),
    // Explicit pilot gate, independent of the public read-only catalog.
    'multi_room_enabled' => env('BOOKING_MULTI_ROOM_ENABLED', false),
    'multi_room_hotel_ids' => env('BOOKING_MULTI_ROOM_HOTEL_IDS', ''),
    'public_holds_enabled' => env('BOOKING_PUBLIC_HOLDS_ENABLED', false),
    'public_reservations_enabled' => env('BOOKING_PUBLIC_RESERVATIONS_ENABLED', false),
    // Consent-based analytics is independent of booking/payment activation.
    'website_promotions_enabled' => env('BOOKING_WEBSITE_PROMOTIONS_ENABLED', false),
    'website_promotions_hotel_ids' => env('BOOKING_WEBSITE_PROMOTIONS_HOTEL_IDS', ''),
    'public_analytics_enabled' => env('BOOKING_PUBLIC_ANALYTICS_ENABLED', false),
    'public_analytics_hotel_ids' => env('BOOKING_PUBLIC_ANALYTICS_HOTEL_IDS', ''),
    // Explicit hotelId:userId mapping for automatic confirmations. Never select an arbitrary staff account.
    // Confirmation delivery is independent of booking/payment activation.
    'guest_email_delivery_enabled' => env('BOOKING_GUEST_EMAIL_DELIVERY_ENABLED', false),
    'guest_email_hotel_ids' => env('BOOKING_GUEST_EMAIL_HOTEL_IDS', ''),
    'guest_cancellation_enabled' => env('BOOKING_GUEST_CANCELLATION_ENABLED', false),
    'guest_lookup_enabled' => env('BOOKING_GUEST_LOOKUP_ENABLED', false),
    'guest_lookup_hotel_ids' => env('BOOKING_GUEST_LOOKUP_HOTEL_IDS', ''),
    'public_actor_map' => env('BOOKING_PUBLIC_ACTOR_MAP', ''),
    'tax_delta_amendments_enabled' => (bool) env('BOOKING_TAX_DELTA_AMENDMENTS_ENABLED', false),
    // Do not enable until folio, amendments, cancellation and accounting acceptance pass.
    'tax_charge_writes_enabled' => (bool) env('BOOKING_TAX_CHARGE_WRITES_ENABLED', false),
    'tax_charge_hotel_ids' => env('BOOKING_TAX_CHARGE_HOTEL_IDS', ''),
    'dynamic_pricing_enabled' => env('BOOKING_DYNAMIC_PRICING_ENABLED', false),
    // Enable only after priced amendment accounting regression and acceptance.
    'priced_amendments_enabled' => env('BOOKING_PRICED_AMENDMENTS_ENABLED', false),
    // Keep no-show financial writes disabled until accounting acceptance.
    'no_show_adjustments_enabled' => env('BOOKING_NO_SHOW_ADJUSTMENTS_ENABLED', false),
    'no_show_adjustments_hotel_ids' => env('BOOKING_NO_SHOW_ADJUSTMENTS_HOTEL_IDS', ''),
    'no_show_cutoff_next_day' => env('BOOKING_NO_SHOW_CUTOFF_NEXT_DAY', '06:00'),
    // Conservative initial operating defaults, replace with versioned hotel-level
    // settings when the client has a different reservation policy.
    'inventory_unit' => 'room_type',
    'assignment_timing' => 'before_arrival',
    'consuming_states' => ['confirmed', 'checked_in'],
    'released_states' => ['cancelled', 'checked_out', 'no_show'],
    // Legacy/unclassified records block capacity until reviewed.
    'unclassified_records_block_inventory' => true,
    'overbooking' => false,
    'minimum_nights' => 1,
    'maximum_nights' => 31,
    'cancellation' => 'admin_only_confirmed',
    // No payment, rate quote or temporary hold is implied by confirmation.
    'payments_enabled' => false,
    'temporary_holds_enabled' => false,
];

<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PublicBookingCatalogController;
use App\Http\Controllers\Api\PublicBookingHoldController;
use App\Http\Controllers\Api\PublicReservationController;
use App\Http\Controllers\Api\OnlineBookingPaymentController;
use Illuminate\Support\Facades\Route;

Route::prefix('hotels/{slug}')->where(['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'])->middleware('throttle:30,1,public-booking')->group(function (): void {
    require __DIR__.'/public-multi-room.php';
    Route::get('/', [PublicBookingCatalogController::class, 'profile']);
    Route::prefix('analytics')->group(function (): void {
        Route::post('/session', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'start'])->middleware('throttle:10,1,analytics-session');
        Route::post('/event', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'event'])->middleware('throttle:20,1,analytics-event');
        Route::post('/checkout', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'link'])->middleware('throttle:10,1,analytics-checkout');
        Route::post('/forget', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'forget'])->middleware('throttle:5,1,analytics-forget');
    });
    Route::get('/logo', [PublicBookingCatalogController::class, 'logo']);
    Route::get('/room-types', [PublicBookingCatalogController::class, 'rooms']);
    Route::get('/room-types/{type}/photos/{photo}', [PublicBookingCatalogController::class, 'photo'])->whereNumber('type')->where('photo', 'legacy|[0-9]+');
    Route::get('/offers', [\App\Http\Controllers\Api\WebsitePromotionController::class, 'offers']);
    Route::get('/policies', [PublicBookingCatalogController::class, 'policies']);
    Route::get('/availability-calendar', [\App\Http\Controllers\Api\WebsitePricingCalendarController::class, 'publicCalendar'])->middleware('throttle:10,1,public-calendar');
    Route::get('/availability', [PublicBookingCatalogController::class, 'availability']);
    Route::post('/quotes', [PublicBookingCatalogController::class, 'quote'])->middleware('throttle:10,1,public-booking-quotes');
    Route::post('/live-payment-sessions', [\App\Http\Controllers\Api\LiveGatewayPaymentController::class, 'store'])->middleware('throttle:5,1,live-checkout');
    Route::post('/live-payment-sessions/{hold}/status', [\App\Http\Controllers\Api\LiveGatewayPaymentController::class, 'status'])->whereUuid('hold')->middleware('throttle:15,1,live-checkout-status');
    Route::post('/payment-sessions', [OnlineBookingPaymentController::class, 'store'])->middleware('throttle:5,1,public-payment-session');
    Route::post('/payment-sessions/{hold}/status', [OnlineBookingPaymentController::class, 'status'])->whereUuid('hold')->middleware('throttle:15,1,public-payment-status');
    Route::post('/bookings', [PublicReservationController::class, 'store'])->middleware('throttle:5,1,public-booking-create');
    Route::post('/bookings/{hold}/status', [PublicReservationController::class, 'status'])->whereUuid('hold')->middleware('throttle:20,1,public-booking-status');
    Route::post('/manage-booking/code', [\App\Http\Controllers\Api\GuestBookingLookupController::class,'requestCode'])->middleware('throttle:5,1,guest-lookup-code');
    Route::post('/manage-booking/verify', [\App\Http\Controllers\Api\GuestBookingLookupController::class,'verify'])->middleware('throttle:10,1,guest-lookup-verify');
    Route::post('/manage-booking/details', [\App\Http\Controllers\Api\GuestBookingLookupController::class,'details'])->middleware('throttle:20,1,guest-lookup-details');
    Route::post('/manage-booking/cancellation-preview', [\App\Http\Controllers\Api\GuestBookingLookupController::class,'cancellationPreview'])->middleware('throttle:10,1,guest-cancel-preview');
    Route::post('/manage-booking/cancellation', [\App\Http\Controllers\Api\GuestBookingLookupController::class,'cancel'])->middleware('throttle:5,1,guest-cancel-submit');
    Route::post('/manage-booking/logout', [\App\Http\Controllers\Api\GuestBookingLookupController::class,'logout'])->middleware('throttle:10,1,guest-lookup-logout');
    Route::post('/booking-holds', [PublicBookingHoldController::class, 'store'])->middleware('throttle:5,1,public-booking-holds');
    Route::post('/booking-holds/{hold}/status', [PublicBookingHoldController::class, 'status'])->whereUuid('hold')->middleware('throttle:20,1,public-booking-hold-status');
    Route::post('/booking-holds/{hold}/release', [PublicBookingHoldController::class, 'release'])->whereUuid('hold')->middleware('throttle:10,1,public-booking-hold-release');
});

<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OnlineBookingPreviewController;
use App\Http\Controllers\Api\PublicBookingHoldController;
use Illuminate\Support\Facades\Route;

Route::get('/online-booking-preview', [OnlineBookingPreviewController::class, 'catalog'])->middleware('throttle:60,1');
Route::put('/online-booking-preview/room-types/{type}/rate', [OnlineBookingPreviewController::class, 'rate'])->whereNumber('type')->middleware('throttle:20,1');
Route::get('/online-booking-preview/availability-calendar', [\App\Http\Controllers\Api\WebsitePricingCalendarController::class, 'staffCalendar'])->middleware('throttle:20,1');
Route::get('/online-booking-preview/availability', [OnlineBookingPreviewController::class, 'availability'])->middleware('throttle:30,1');
Route::post('/online-booking-preview/quotes', [OnlineBookingPreviewController::class, 'quote'])->middleware('throttle:20,1');

Route::get('/website-inventory/room-types/{type}', [\App\Http\Controllers\Api\WebsiteInventoryController::class, 'index'])->whereNumber('type')->middleware('throttle:60,1');
Route::put('/website-inventory/room-types/{type}', [\App\Http\Controllers\Api\WebsiteInventoryController::class, 'save'])->whereNumber('type')->middleware('throttle:20,1');

Route::get('/online-booking-holds', [PublicBookingHoldController::class, 'index'])->middleware('throttle:60,1');

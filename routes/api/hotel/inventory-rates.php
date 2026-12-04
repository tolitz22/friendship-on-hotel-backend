<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationFinanceController;
use App\Http\Controllers\Api\RoomInventoryController;
use Illuminate\Support\Facades\Route;

// Explicitly delegated; existing rate/inventory services retain hotel scoping,
// conflict detection and audit records.
Route::post('/inventory-blocks', [RoomInventoryController::class, 'block'])->middleware('hotel.permission:inventory.block');
Route::post('/inventory-blocks/{block}/release', [RoomInventoryController::class, 'release'])->whereNumber('block')->middleware('hotel.permission:inventory.release');
Route::patch('/rate-plans/{plan}/base-rate', [ReservationFinanceController::class, 'updateBaseRate'])->whereNumber('plan')->middleware('throttle:20,1')->middleware('hotel.permission:rates.base_update');
Route::get('/rate-plans/{plan}/booking-policies', [\App\Http\Controllers\Api\RateBookingPolicyController::class, 'index'])->whereNumber('plan')->middleware('hotel.permission:rates.calendar');
Route::post('/rate-plans/{plan}/booking-policies', [\App\Http\Controllers\Api\RateBookingPolicyController::class, 'store'])->whereNumber('plan')->middleware('throttle:10,1')->middleware('hotel.permission:rates.restrictions_manage');
Route::get('/rate-plans/{plan}/booking-policy-preview', [\App\Http\Controllers\Api\RateBookingPolicyController::class, 'preview'])->whereNumber('plan')->middleware('hotel.permission:rates.calendar');
Route::get('/rate-plans/{plan}/rules', [\App\Http\Controllers\Api\SeasonalRateController::class, 'index'])->whereNumber('plan')->middleware('hotel.permission:rates.calendar');
Route::post('/rate-plans/{plan}/bulk-overrides', [\App\Http\Controllers\Api\SeasonalRateController::class, 'bulk'])->whereNumber('plan')->middleware('throttle:10,1')->middleware('hotel.permission:rates.daily_update');
Route::post('/rate-plans/{plan}/rules', [\App\Http\Controllers\Api\SeasonalRateController::class, 'store'])->whereNumber('plan')->middleware('throttle:20,1')->middleware('hotel.permission:rates.seasonal_manage');
Route::put('/rate-plans/{plan}/rules/{rule}', [\App\Http\Controllers\Api\SeasonalRateController::class, 'update'])->whereNumber('plan')->whereNumber('rule')->middleware('throttle:20,1')->middleware('hotel.permission:rates.seasonal_manage');
Route::post('/rate-plans/{plan}/rules/{rule}/retire', [\App\Http\Controllers\Api\SeasonalRateController::class, 'retire'])->whereNumber('plan')->whereNumber('rule')->middleware('throttle:20,1')->middleware('hotel.permission:rates.seasonal_manage');
Route::get('/rate-plans/{plan}/seasonal-preview', [\App\Http\Controllers\Api\SeasonalRateController::class, 'preview'])->whereNumber('plan')->middleware('hotel.permission:rates.calendar');

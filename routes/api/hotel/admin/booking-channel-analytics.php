<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BookingChannelAnalyticsController;
use Illuminate\Support\Facades\Route;

Route::get('/website-promotions', [\App\Http\Controllers\Api\WebsitePromotionController::class, 'index'])->middleware('throttle:30,1');
Route::post('/website-promotions', [\App\Http\Controllers\Api\WebsitePromotionController::class, 'store'])->middleware('throttle:10,1');
Route::post('/website-promotions/{promotion}/retire', [\App\Http\Controllers\Api\WebsitePromotionController::class, 'retire'])->whereNumber('promotion')->middleware('throttle:10,1');
Route::get('/reports/booking-channel-analytics', BookingChannelAnalyticsController::class)
    ->middleware('throttle:30,1');

Route::get('/reports/website-conversion', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'report'])
    ->middleware('throttle:30,1');

Route::get('/reports/complimentary-authorizations', \App\Http\Controllers\Api\ComplimentaryAuthorizationController::class)
    ->middleware('throttle:30,1');

Route::get('/reports/revenue-by-source', \App\Http\Controllers\Api\RevenueBySourceReportController::class)
    ->middleware('throttle:30,1');

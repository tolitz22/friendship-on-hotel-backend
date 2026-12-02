<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BookingChannelAnalyticsController;
use Illuminate\Support\Facades\Route;

Route::get('/reports/booking-channel-analytics', BookingChannelAnalyticsController::class)
    ->middleware('throttle:30,1');

Route::get('/reports/website-conversion', [\App\Http\Controllers\Api\OnlineBookingAnalyticsController::class, 'report'])
    ->middleware('throttle:30,1');

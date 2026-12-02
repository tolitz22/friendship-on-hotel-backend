<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BookingChannelAnalyticsController;
use Illuminate\Support\Facades\Route;

Route::get('/reports/booking-channel-analytics', BookingChannelAnalyticsController::class)
    ->middleware('throttle:30,1');

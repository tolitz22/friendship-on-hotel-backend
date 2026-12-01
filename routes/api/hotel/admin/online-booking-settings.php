<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OnlineBookingSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/online-booking-settings', [OnlineBookingSettingsController::class, 'show'])->middleware('throttle:60,1');
Route::put('/online-booking-settings', [OnlineBookingSettingsController::class, 'update'])->middleware('throttle:20,1');

require __DIR__.'/online-booking-notifications.php';

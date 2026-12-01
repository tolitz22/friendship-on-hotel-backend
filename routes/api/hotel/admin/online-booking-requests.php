<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PublicReservationController;
use Illuminate\Support\Facades\Route;

Route::get('/online-booking-requests', [PublicReservationController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-requests/{hold}/confirm', [PublicReservationController::class, 'confirm'])->whereUuid('hold')->middleware('throttle:20,1');
Route::post('/online-booking-requests/{hold}/reject', [PublicReservationController::class, 'reject'])->whereUuid('hold')->middleware('throttle:20,1');

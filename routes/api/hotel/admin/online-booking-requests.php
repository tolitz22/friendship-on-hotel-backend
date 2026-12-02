<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PublicReservationController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/website-multi-room.php';

Route::get('/online-booking-requests', [PublicReservationController::class, 'index'])->middleware('throttle:60,1');
Route::post('/online-booking-requests/{hold}/confirm', [PublicReservationController::class, 'confirm'])->whereUuid('hold')->middleware('throttle:20,1');
Route::post('/online-booking-requests/{hold}/reject', [PublicReservationController::class, 'reject'])->whereUuid('hold')->middleware('throttle:20,1');

Route::get('/online-booking-request-summary', [\App\Http\Controllers\Api\OnlineBookingRequestSummaryController::class,'__invoke'])->middleware('throttle:60,1');

Route::get('/guest-cancellation-requests',[\App\Http\Controllers\Api\GuestCancellationRequestController::class,'index'])->middleware('throttle:60,1');
Route::post('/guest-cancellation-requests/{id}/resolve',[\App\Http\Controllers\Api\GuestCancellationRequestController::class,'resolve'])->whereUuid('id')->middleware('throttle:10,1');

<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationBookingController;
use App\Http\Controllers\Api\RoomReadinessController;
use App\Http\Controllers\Api\ReadinessEnforcementPolicyController;
use App\Http\Controllers\Api\RoomReadinessDashboardController;
use App\Http\Controllers\Api\RoomRackController;
use App\Http\Controllers\Api\RoomInventoryStatusController;
use App\Http\Controllers\Api\RoomConflictDiagnosticsController;
use Illuminate\Support\Facades\Route;

Route::get('/rooms/{room}/reservation-overlaps', RoomConflictDiagnosticsController::class)->middleware('hotel.permission:rooms.read');
Route::get('/rooms/{room}/readiness', [RoomReadinessController::class, 'show'])->whereNumber('room')->middleware('hotel.permission:rooms.read');
Route::get('/rooms/{room}/readiness/history', [RoomReadinessController::class, 'history'])->whereNumber('room')->middleware('hotel.permission:rooms.read');
Route::get('/readiness/dashboard', RoomReadinessDashboardController::class)->middleware('hotel.permission:rooms.read');
Route::get('/rooms/rack', RoomRackController::class)
    ->middleware('hotel.permission:reservation.read');
Route::get('/room-inventory-status', RoomInventoryStatusController::class)
    ->middleware('hotel.permission:reservation.read');
Route::get('/readiness/enforcement-policy', [ReadinessEnforcementPolicyController::class, 'show']);
Route::get('/readiness/enforcement-policy/history', [ReadinessEnforcementPolicyController::class, 'history'])->middleware('hotel.permission:settings.readiness_history');

Route::post('/bookings/{booking}/no-show', [ReservationBookingController::class, 'noShow'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.check_in')->middleware('throttle:20,1');

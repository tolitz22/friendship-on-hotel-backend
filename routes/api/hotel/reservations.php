<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationRecordController;
use App\Http\Controllers\Api\ReservationHistoryController;
use App\Http\Controllers\Api\ReservationTurnoverController;
use App\Http\Controllers\Api\FrontDeskNotificationController;
use App\Http\Controllers\Api\FrontDeskReservationController;
use App\Http\Controllers\Api\ReservationFinanceController;
use App\Http\Controllers\Api\RoomInventoryController;
use App\Http\Controllers\Api\ReservationSpecialRequestController;
use App\Http\Controllers\Api\ReservationDemandReportController;
use Illuminate\Support\Facades\Route;

Route::get('/reservation-records', [ReservationRecordController::class, 'index'])->middleware('hotel.permission:reservation.read');
Route::get('/reservation-records/{booking}', [ReservationRecordController::class, 'show'])->whereNumber('booking')->middleware('hotel.permission:reservation.read');
Route::get('/bookings/{booking}/history', ReservationHistoryController::class)->whereNumber('booking')->middleware('hotel.permission:reservation.read');
Route::get('/bookings/{booking}/special-requests', [ReservationSpecialRequestController::class,'index'])->whereNumber('booking')->middleware('hotel.permission:reservation.read');
Route::post('/bookings/{booking}/special-requests', [ReservationSpecialRequestController::class,'store'])->whereNumber('booking')->middleware('hotel.permission:booking.special_request');
Route::get('/bookings/{booking}/turnover', ReservationTurnoverController::class)->whereNumber('booking')->middleware('hotel.permission:reservation.read');
Route::get('/reservation-demand', ReservationDemandReportController::class)->middleware('hotel.permission:reports.demand');
Route::get('/room-type-availability', [RoomInventoryController::class, 'availability'])->middleware('hotel.permission:availability.read');
Route::get('/reports/booking-forecast', [RoomInventoryController::class, 'forecast'])
    ->middleware('hotel.permission:reservation.read')->middleware('hotel.permission:reports.forecast');
Route::get('/front-desk/notifications', FrontDeskNotificationController::class)
    ->middleware('hotel.permission:reservation.read');
Route::get('/front-desk/manifest', [FrontDeskReservationController::class, 'manifest'])->middleware('hotel.permission:reservation.read');
Route::get('/rate-plans', [ReservationFinanceController::class, 'rates'])->middleware('hotel.permission:rates.read');
Route::post('/dynamic-room-quote', [\App\Http\Controllers\Api\BookingDynamicQuoteController::class, 'quote'])->middleware('hotel.permission:booking.create')->middleware('throttle:30,1');
Route::get('/room-quotes', [ReservationFinanceController::class, 'quote'])->middleware('hotel.permission:rates.read');

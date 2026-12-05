<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationBookingController;
use App\Http\Controllers\Api\GroupReservationController;
use App\Http\Controllers\Api\GroupAllotmentController;
use App\Http\Controllers\Api\GroupFinanceController;
use App\Http\Controllers\Api\FrontDeskReservationController;
use App\Http\Controllers\Api\RoomInventoryController;
use Illuminate\Support\Facades\Route;

// Phase 50: explicit low-risk operational permissions; all other
// sensitive mutations remain inside the administrator group.
Route::get('/inventory-blocks', [RoomInventoryController::class, 'blocks'])
    ->middleware('hotel.permission:inventory.blocks.read');
Route::get('/group-allotments', [GroupAllotmentController::class, 'index'])
    ->middleware('hotel.permission:reservation.read');
Route::post('/group-allotments', [GroupAllotmentController::class, 'store'])
    ->middleware('hotel.admin')->middleware('throttle:10,1');
Route::post('/group-allotments/{allotment}/release', [GroupAllotmentController::class, 'release'])
    ->whereNumber('allotment')->middleware('hotel.admin')->middleware('throttle:10,1');
Route::get('/group-reservations/{group}/financial-summary', GroupFinanceController::class)
    ->whereNumber('group')->middleware('hotel.permission:finance.read');
Route::post('/group-reservations/{group}/bookings/{booking}/payments/{payment}/allocations',
    [GroupFinanceController::class, 'allocate'])
    ->whereNumber('group')->whereNumber('booking')->whereNumber('payment')
    ->middleware('hotel.admin')->middleware('throttle:10,1');
Route::get('/group-reservations', [GroupReservationController::class, 'index'])
    ->middleware('hotel.permission:reservation.read');
Route::get('/group-reservations/{group}', [GroupReservationController::class, 'show'])
    ->whereNumber('group')->middleware('hotel.permission:reservation.read');
Route::post('/group-reservations', [GroupReservationController::class, 'store'])
    ->middleware('hotel.permission:booking.create')->middleware('throttle:10,1');
Route::post('/bookings', [ReservationBookingController::class, 'store'])
    ->middleware('hotel.permission:booking.create');
Route::get('/booking-room-choices', [RoomInventoryController::class, 'bookingRoomChoices'])
    ->middleware('hotel.permission:booking.assign_room');
Route::get('/bookings/{booking}/room-choices', [RoomInventoryController::class, 'assignmentOptions'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.assign_room');
Route::post('/bookings/{booking}/transfer-room', [RoomInventoryController::class, 'transfer'])
    ->whereNumber('booking')->middleware(['hotel.permission:booking.assign_room', 'hotel.permission:booking.transfer_room'])->middleware('throttle:20,1');
Route::patch('/bookings/{booking}/assign-room', [RoomInventoryController::class, 'assign'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.assign_room');
Route::post('/bookings/{booking}/check-in', [ReservationBookingController::class, 'checkIn'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.check_in');
Route::post('/bookings/{booking}/extend-stay', [FrontDeskReservationController::class, 'extend'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.extend');
Route::post('/bookings/{booking}/departure-follow-up', [FrontDeskReservationController::class, 'followUp'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.departure_followup');
Route::post('/bookings/{booking}/check-out', [ReservationBookingController::class, 'checkOut'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.check_out');

Route::get('/bookings/{booking}/room-group', [GroupReservationController::class, 'bookingGroup'])
    ->whereNumber('booking')->middleware('hotel.permission:reservation.read');
Route::post('/bookings/{booking}/additional-rooms', [GroupReservationController::class, 'addBookingRoom'])
    ->whereNumber('booking')->middleware(['hotel.permission:booking.create', 'hotel.permission:booking.add_room'])->middleware('throttle:10,1');

// Routine cancellation uses the existing delegated booking-write permission.
Route::post('/bookings/{booking}/cancel-direct', [ReservationBookingController::class, 'cancelDirect'])
    ->whereNumber('booking')->middleware('hotel.permission:booking.cancel')->middleware('throttle:20,1');

// Calendar date changes use explicit booking permissions; the service separately protects past dates.
Route::post('/bookings/{booking}/calendar-move/preview', [FrontDeskReservationController::class, 'previewAmendment'])
    ->whereNumber('booking')->middleware(['hotel.permission:booking.extend', 'hotel.permission:booking.assign_room', 'hotel.permission:calendar.read', 'hotel.permission:reservation.read'])->middleware('throttle:30,1');
Route::patch('/bookings/{booking}/calendar-move', [FrontDeskReservationController::class, 'amend'])
    ->whereNumber('booking')->middleware(['hotel.permission:booking.extend', 'hotel.permission:booking.assign_room', 'hotel.permission:calendar.read', 'hotel.permission:reservation.read'])->middleware('throttle:20,1');

Route::post('/bookings/{booking}/calendar-group-move/preview', [FrontDeskReservationController::class, 'previewGroupCalendarMove'])
    ->whereNumber('booking')->middleware(['hotel.permission:booking.extend', 'hotel.permission:booking.assign_room', 'hotel.permission:calendar.read', 'hotel.permission:reservation.read'])->middleware('throttle:30,1');
Route::patch('/bookings/{booking}/calendar-group-move', [FrontDeskReservationController::class, 'saveGroupCalendarMove'])
    ->whereNumber('booking')->middleware(['hotel.permission:booking.extend', 'hotel.permission:booking.assign_room', 'hotel.permission:calendar.read', 'hotel.permission:reservation.read'])->middleware('throttle:20,1');

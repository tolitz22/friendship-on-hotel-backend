<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PropertyCatalogSummaryController;
use App\Http\Controllers\Api\HotelController;
use App\Http\Controllers\Api\RoomCatalogController;
use App\Http\Controllers\Api\RoomCalendarController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HotelController::class, 'show']);
Route::get('/logo', [HotelController::class, 'logo']);
Route::get('/room-types', [RoomCatalogController::class, 'roomTypes']);
Route::get('/room-types/{type}/photo', [RoomCatalogController::class, 'roomTypePhoto'])->whereNumber('type');
Route::get('/rooms', [RoomCatalogController::class, 'rooms']);
Route::get('/room-calendar', RoomCalendarController::class)->middleware('hotel.permission:reservation.read')->middleware('hotel.permission:calendar.read');
Route::get('/catalog-summary', PropertyCatalogSummaryController::class);

Route::get('/staff-dashboard', \App\Http\Controllers\Api\StaffDashboardController::class)->middleware('throttle:30,1');

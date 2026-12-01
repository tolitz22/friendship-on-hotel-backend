<?php

declare(strict_types=1);

use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\GuestStayHistoryController;
use Illuminate\Support\Facades\Route;

Route::post('/guests', [GuestController::class, 'store'])->middleware(['hotel.permission:guest.create', 'hotel.permission:guest.read', 'throttle:20,1,pms-register-guest']);
Route::get('/guests', [GuestController::class, 'index'])->middleware('hotel.permission:guest.read');
Route::get('/guests/{guest}', [GuestController::class, 'show'])->whereNumber('guest')->middleware('hotel.permission:guest.read');
Route::get('/guests/{guest}/stays', GuestStayHistoryController::class)->whereNumber('guest')->middleware('hotel.permission:guest.read');

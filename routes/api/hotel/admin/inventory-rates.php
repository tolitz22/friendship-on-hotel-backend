<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReservationFinanceController;
use App\Http\Controllers\Api\RoomInventoryController;
use Illuminate\Support\Facades\Route;

Route::post('/rate-plans', [ReservationFinanceController::class, 'createRate'])->middleware('hotel.permission:rates.plan_create');

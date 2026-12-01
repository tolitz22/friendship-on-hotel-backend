<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\StaffPasswordController;
use App\Http\Controllers\Api\SpaSessionController;
use App\Http\Controllers\Api\HotelController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::post('/auth/spa-logout', [SpaSessionController::class, 'logout']);
Route::post('/auth/change-password', [StaffPasswordController::class, 'change'])->middleware('throttle:5,1');
Route::get('/hotels', [HotelController::class, 'index']);

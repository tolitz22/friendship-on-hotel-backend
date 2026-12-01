<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PublicHotelProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/public-profile', [PublicHotelProfileController::class, 'show'])->middleware('throttle:60,1');
Route::put('/public-profile', [PublicHotelProfileController::class, 'update'])->middleware('throttle:20,1');

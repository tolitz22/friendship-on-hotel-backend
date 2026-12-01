<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PublicRoomTypeController;
use Illuminate\Support\Facades\Route;

Route::prefix('room-types/{type}/website')->where(['type' => '[0-9]+'])->group(function (): void {
    Route::get('/', [PublicRoomTypeController::class, 'show'])->middleware('throttle:60,1');
    Route::put('/', [PublicRoomTypeController::class, 'update'])->middleware('throttle:30,1');
    Route::post('/photos', [PublicRoomTypeController::class, 'upload'])->middleware('throttle:15,1');
    Route::get('/photos/{photo}', [PublicRoomTypeController::class, 'photo'])->whereNumber('photo')->middleware('throttle:120,1');
    Route::delete('/photos/{photo}', [PublicRoomTypeController::class, 'remove'])->whereNumber('photo')->middleware('throttle:20,1');
});

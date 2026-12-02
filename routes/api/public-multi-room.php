<?php

declare(strict_types=1);

use App\Http\Controllers\Api\WebsiteMultiRoomController;
use Illuminate\Support\Facades\Route;

Route::prefix('multi-room')->group(function (): void {
    Route::post('/quotes', [WebsiteMultiRoomController::class, 'quote'])->middleware('throttle:5,1,multi-room-quote');
    Route::post('/holds', [WebsiteMultiRoomController::class, 'hold'])->middleware('throttle:5,1,multi-room-hold');
    Route::post('/holds/{checkout}/status', [WebsiteMultiRoomController::class, 'status'])->whereUuid('checkout');
    Route::post('/holds/{checkout}/release', [WebsiteMultiRoomController::class, 'release'])->whereUuid('checkout');
    Route::post('/holds/{checkout}/submit', [WebsiteMultiRoomController::class, 'submit'])->whereUuid('checkout')->middleware('throttle:5,1,multi-room-submit');
});

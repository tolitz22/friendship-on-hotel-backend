<?php

declare(strict_types=1);

use App\Http\Controllers\Api\WebsiteMultiRoomController;
use Illuminate\Support\Facades\Route;

Route::get('/website-multi-room', [WebsiteMultiRoomController::class, 'index'])->middleware('throttle:60,1');
Route::post('/website-multi-room/{checkout}/confirm', [WebsiteMultiRoomController::class, 'confirm'])->whereUuid('checkout')->middleware('throttle:10,1');
Route::post('/website-multi-room/{checkout}/reject', [WebsiteMultiRoomController::class, 'reject'])->whereUuid('checkout')->middleware('throttle:10,1');

<?php

declare(strict_types=1);

use App\Http\Controllers\Api\WebsiteMultiRoomController;
use Illuminate\Support\Facades\Route;

Route::post('/website-multi-room/payment-preview', [\App\Http\Controllers\Api\MultiRoomPaymentPreviewController::class, '__invoke'])->middleware('throttle:10,1');
Route::get('/website-multi-room/gateway-attempts', [\App\Http\Controllers\Api\MultiRoomGatewayRegistryController::class, 'index'])->middleware('throttle:30,1');
Route::post('/website-multi-room/gateway-attempts', [\App\Http\Controllers\Api\MultiRoomGatewayRegistryController::class, 'store'])->middleware('throttle:5,1');
Route::post('/website-multi-room/gateway-attempts/{attempt}/reconcile', [\App\Http\Controllers\Api\MultiRoomGatewayRegistryController::class, 'reconcile'])->whereUuid('attempt')->middleware('throttle:10,1');
Route::get('/website-multi-room', [WebsiteMultiRoomController::class, 'index'])->middleware('throttle:60,1');
Route::post('/website-multi-room/{checkout}/confirm', [WebsiteMultiRoomController::class, 'confirm'])->whereUuid('checkout')->middleware('throttle:10,1');
Route::post('/website-multi-room/{checkout}/reject', [WebsiteMultiRoomController::class, 'reject'])->whereUuid('checkout')->middleware('throttle:10,1');

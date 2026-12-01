<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/push-access', [\App\Http\Middleware\EnsurePushAccess::class, 'capability']);
Route::get('/push-preferences', [\App\Http\Controllers\Api\PushPreferenceController::class, 'show'])->middleware([\App\Http\Middleware\EnsurePushAccess::class, 'throttle:30,1,pms-get-push-preferences']);
Route::put('/push-preferences', [\App\Http\Controllers\Api\PushPreferenceController::class, 'update'])->middleware([\App\Http\Middleware\EnsurePushAccess::class, 'throttle:30,1,pms-put-push-preferences']);
Route::prefix('push-subscriptions')->middleware([\App\Http\Middleware\EnsurePushAccess::class, 'throttle:30,1,pms-push-subscriptions'])->group(function (): void {
    Route::get('/', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'store']);
    Route::delete('/{subscription}', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'destroy'])->whereNumber('subscription');
});
